<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Audit\Infrastructure\Repositories;

use FlexChassis\Kernel\Database\TenantSqlTransaction;
use FlexChassis\Kernel\Scope\ScopeContext;
use FlexChassis\Wire\WireError;
use FlexCrm\Modules\Audit\Application\Ports\AuditLogRepository;
use FlexCrm\Modules\Audit\Domain\AuditCanonicalRow;
use FlexCrm\Modules\Audit\Domain\AuditCursor;
use FlexCrm\Modules\Audit\Domain\AuditPartition;
use FlexCrm\Modules\Audit\Domain\AuditScope;
use Illuminate\Database\ConnectionInterface;
use RuntimeException;

final readonly class PgAuditLog implements AuditLogRepository
{
    private const PROJECTION = <<<'SQL'
        id::text, seq::text, tx_id::text, to_char(created_at AT TIME ZONE 'UTC', 'YYYY-MM-DD"T"HH24:MI:SS.US"Z"') AS created_at,
        company_id::text, actor_json::text, action, entity_type, entity_id, before_diff::text, after_diff::text,
        operation_id, traceparent, redaction_version, encode(leaf_hash, 'hex') AS leaf_hash,
        encode(pii_diff_ciphertext, 'hex') AS pii_diff_ciphertext, pii_subject_key_id::text
        SQL;

    public function __construct(private ConnectionInterface $db, private AuditCanonicalRow $canonical) {}

    public function append(ScopeContext $scope, array $row, ?string $inputHash = null): string
    {
        AuditScope::requireBound($scope);
        $digest = $inputHash ?? hash('sha256', $this->canonical->encode($row));
        if ($this->db->transactionLevel() > 0) {
            return $this->appendInScope($row, $digest);
        }

        return TenantSqlTransaction::run($this->db, $scope, fn () => $this->appendInScope($row, $digest));
    }

    public function replay(ScopeContext $scope, string $operationId, string $inputHash): ?string
    {
        AuditScope::requireBound($scope);

        return TenantSqlTransaction::readOnly($this->db, $scope, fn () => $this->receipt($operationId, $inputHash));
    }

    private function receipt(string $operation, string $digest): ?string
    {
        $receipt = $this->db->selectOne(
            'SELECT event_id, input_hash FROM audit.sys_audit_append_receipts WHERE operation_id = ?', [$operation], false,
        );
        if ($receipt !== null && !hash_equals($receipt->input_hash, $digest)) {
            throw new WireError('audit_operation_conflict', 409, 'Audit operation was already used.');
        }

        return $receipt?->event_id;
    }

    private function appendInScope(array $row, string $digest): string
    {
        $operation = $row['operation_id'];
        if (!$this->db->scalar('SELECT pg_try_advisory_xact_lock(hashtextextended(?, 6402))', [$operation])) {
            throw new WireError('audit_append_in_progress', 409, 'Audit append is in progress.', true);
        }
        $receipt = $this->receipt($operation, $digest);
        if ($receipt !== null) {
            return $receipt;
        }

        $generated = $this->db->selectOne(<<<'SQL'
            SELECT uuidv7()::text AS id, nextval('audit.sys_audit_log_seq_seq')::text AS seq,
                pg_current_xact_id()::text AS tx_id,
                to_char(clock_timestamp() AT TIME ZONE 'UTC', 'YYYY-MM-DD"T"HH24:MI:SS.US"Z"') AS created_at
            SQL);
        if ($generated === null) {
            throw new RuntimeException('No generated audit identity.');
        }
        // Always override id/seq/tx_id/created_at with database-generated values so callers cannot backdate created_at.
        $row = array_merge($row, (array) $generated);
        if (!$this->db->insert('INSERT INTO audit.sys_audit_append_receipts VALUES (?, ?, ?, ?)',
            [$operation, $row['company_id'], $row['id'], $digest])) {
            throw new RuntimeException('Unable to store the append receipt.');
        }
        if (!$this->db->insert(<<<'SQL'
            INSERT INTO audit.sys_audit_log
                (id, seq, tx_id, created_at, company_id, actor_json, action, entity_type, entity_id,
                before_diff, after_diff, operation_id, traceparent, redaction_version,
                leaf_hash, pii_diff_ciphertext, pii_subject_key_id) OVERRIDING SYSTEM VALUE
            VALUES (?, ?, ?::xid8, ?, ?, ?::jsonb, ?, ?, ?, ?::jsonb, ?::jsonb, ?, ?, ?, decode(?, 'hex'), decode(?, 'hex'), ?)
            SQL, [
            $row['id'], $row['seq'], $row['tx_id'], $row['created_at'], $row['company_id'],
            json_encode($row['actor_json'], JSON_THROW_ON_ERROR), $row['action'], $row['entity_type'], $row['entity_id'],
            $row['before_diff'] === null ? null : json_encode($row['before_diff'], JSON_THROW_ON_ERROR),
            $row['after_diff'] === null ? null : json_encode($row['after_diff'], JSON_THROW_ON_ERROR),
            $operation, $row['traceparent'], $row['redaction_version'], bin2hex($this->canonical->leaf($row)),
            $row['pii_diff_ciphertext'], $row['pii_subject_key_id'],
        ])) {
            throw new RuntimeException('Unable to append the audit event.');
        }

        return $row['id'];
    }

    public function poll(ScopeContext $scope, AuditCursor $cursor, int $limit, ?AuditPartition $partition = null): array
    {
        $range = $partition === null ? '' : ' AND created_at >= ?::timestamptz AND created_at < ?::timestamptz';
        $args = [$cursor->txId, $cursor->seq, $cursor->txId];
        if ($partition !== null) {
            array_push($args, $partition->from->format(DATE_ATOM), $partition->to->format(DATE_ATOM));
        }

        return $this->read($scope, <<<SQL
            WHERE ((tx_id = ?::xid8 AND seq > ?::bigint) OR tx_id > ?::xid8)
                AND tx_id < pg_snapshot_xmin(pg_current_snapshot()){$range}
            ORDER BY log.tx_id ASC, log.seq ASC LIMIT ?
            SQL, [...$args, max(1, min(10000, $limit))]);
    }

    public function page(ScopeContext $scope, ?string $createdAt, ?string $seq, int $limit): array
    {
        $where = $createdAt === null ? '' : 'WHERE (created_at, seq) < (?::timestamptz, ?::bigint)';
        $args = $createdAt === null ? [] : [$createdAt, $seq];

        return $this->read($scope, "{$where} ORDER BY log.created_at DESC, log.seq DESC LIMIT ?", [...$args, $limit]);
    }

    public function export(ScopeContext $scope, AuditCursor $cursor, int $limit, ?string $xmin): array
    {
        return TenantSqlTransaction::readOnly($this->db, $scope, function () use ($scope, $cursor, $limit, $xmin): array {
            $upper = $this->db->scalar(
                'SELECT LEAST(?::xid8, pg_snapshot_xmin(pg_current_snapshot()))::text', [$xmin], false,
            );
            $events = $this->read($scope, <<<'SQL'
                WHERE ((tx_id = ?::xid8 AND seq > ?::bigint) OR tx_id > ?::xid8)
                    AND tx_id < ?::xid8 AND tx_id < pg_snapshot_xmin(pg_current_snapshot())
                ORDER BY log.tx_id ASC, log.seq ASC LIMIT ?
                SQL, [$cursor->txId, $cursor->seq, $cursor->txId, $upper, $limit]);

            return ['snapshot_xmin' => $upper, 'events' => $events];
        });
    }

    public function event(ScopeContext $scope, string $id): ?array
    {
        $rows = $this->read($scope, 'WHERE id = ? LIMIT 2', [$id]);
        if (count($rows) > 1) {
            throw new RuntimeException('Ambiguous audit event identity.');
        }

        return $rows[0] ?? null;
    }

    private function read(ScopeContext $scope, string $query, array $bindings): array
    {
        AuditScope::requireBound($scope);

        return TenantSqlTransaction::readOnly($this->db, $scope, function () use ($query, $bindings): array {
            $rows = $this->db->select('SELECT '.self::PROJECTION.' FROM audit.sys_audit_log log '.$query, $bindings, false);

            return array_map(static function (object $result): array {
                $row = (array) $result;
                foreach (['actor_json', 'before_diff', 'after_diff'] as $field) {
                    $row[$field] = $row[$field] === null ? null : json_decode($row[$field], true, flags: JSON_THROW_ON_ERROR);
                }
                $row['redaction_version'] = (int) $row['redaction_version'];

                return $row;
            }, $rows);
        });
    }
}
