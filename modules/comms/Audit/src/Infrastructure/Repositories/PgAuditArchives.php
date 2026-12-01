<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Audit\Infrastructure\Repositories;

use DateTimeImmutable;
use FlexChassis\Kernel\Database\TenantSqlTransaction;
use FlexChassis\Kernel\Scope\ScopeContext;
use FlexCrm\Modules\Audit\Application\Ports\AuditArchives;
use FlexCrm\Modules\Audit\Domain\AuditPartition;
use Illuminate\Database\ConnectionInterface;
use RuntimeException;

final readonly class PgAuditArchives implements AuditArchives
{
    public function __construct(private ConnectionInterface $db) {}

    public function pending(ScopeContext $scope): array
    {
        return TenantSqlTransaction::readOnly($this->db, $scope, function (): array {
            $rows = $this->db->select(<<<'SQL'
                SELECT i.partition_name FROM audit.sys_audit_archive_intents i
                WHERE to_regclass('audit.' || i.partition_name) IS NOT NULL
                ORDER BY i.partition_name
                SQL);

            return array_map(static fn (object $row): AuditPartition => new AuditPartition($row->partition_name), $rows);
        });
    }

    public function prepare(ScopeContext $scope, AuditPartition $partition, DateTimeImmutable $lockUntil): ?array
    {
        return TenantSqlTransaction::run($this->db, $scope, function () use ($scope, $partition, $lockUntil): ?array {
            if (!$this->db->scalar('SELECT pg_try_advisory_xact_lock(hashtextextended(?, 6404))', [$partition->name])) {
                return null;
            }
            $existing = $this->db->selectOne(<<<'SQL'
                SELECT row_count::text, final_seal_seq::text, to_char(lock_until AT TIME ZONE 'UTC',
                    'YYYY-MM-DD"T"HH24:MI:SS.US"Z"') AS lock_until
                FROM audit.sys_audit_archive_intents WHERE partition_name = ?
                SQL, [$partition->name]);
            if ($existing !== null) {
                return (array) $existing;
            }
            $coverage = $this->coverage($scope, $partition);
            if ($coverage === null) {
                return null;
            }
            $plan = $coverage + ['lock_until' => $lockUntil->format('Y-m-d\TH:i:s.u\Z')];
            if (!$this->db->insert('INSERT INTO audit.sys_audit_archive_intents VALUES (?, ?, ?, ?)',
                [$partition->name, $plan['final_seal_seq'], $plan['row_count'], $plan['lock_until']])) {
                throw new RuntimeException('Unable to stage audit partition archive.');
            }

            return $plan;
        });
    }

    public function coverage(ScopeContext $scope, AuditPartition $partition): ?array
    {
        return TenantSqlTransaction::run($this->db, $scope, function () use ($partition): ?array {
            $row = $this->db->selectOne(<<<SQL
                SELECT count(*)::text AS row_count, max(r.seal_seq)::text AS final_seal_seq,
                    count(*) FILTER (WHERE r.seal_seq IS NULL OR a.tx_id >= pg_snapshot_xmin(pg_current_snapshot()))::text AS uncovered
                FROM audit.{$partition->name} a
                LEFT JOIN audit.audit_merkle_members m ON a.id = m.event_id AND a.created_at = m.created_at
                    AND a.company_id IS NOT DISTINCT FROM m.company_id
                LEFT JOIN audit.audit_merkle_roots r ON m.seal_seq = r.seal_seq AND r.partition_name = ?
                    AND (a.tx_id, a.seq) BETWEEN (r.tx_id_min, r.seq_min) AND (r.tx_id_max, r.seq_max)
                SQL, [$partition->name]);

            return $row === null || $row->uncovered !== '0' ? null
                : ['row_count' => $row->row_count, 'final_seal_seq' => $row->final_seal_seq];
        });
    }

    public function manifest(ScopeContext $scope, AuditPartition $partition): ?array
    {
        return TenantSqlTransaction::readOnly($this->db, $scope, function () use ($partition): ?array {
            $row = $this->db->selectOne(<<<'SQL'
                SELECT partition_name, row_count::text, final_seal_seq::text,
                    to_char(range_from AT TIME ZONE 'UTC', 'YYYY-MM-DD"T"HH24:MI:SS.US"Z"') AS range_from,
                    to_char(range_to AT TIME ZONE 'UTC', 'YYYY-MM-DD"T"HH24:MI:SS.US"Z"') AS range_to,
                    to_char(s3_object_lock_until AT TIME ZONE 'UTC', 'YYYY-MM-DD"T"HH24:MI:SS.US"Z"') AS s3_object_lock_until,
                    s3_uri, encode(sha256_zstd_jsonl, 'hex') AS sha256_zstd_jsonl, signing_key_id,
                    encode(ed25519_signature, 'hex') AS ed25519_signature
                FROM audit.sys_audit_archive_manifest WHERE partition_name = ?
                SQL, [$partition->name]);

            return $row === null ? null : (array) $row;
        });
    }

    public function record(ScopeContext $scope, array $manifest): void
    {
        TenantSqlTransaction::run($this->db, $scope, function () use ($manifest): void {
            $this->db->affectingStatement(<<<'SQL'
                INSERT INTO audit.sys_audit_archive_manifest (partition_name, range_from, range_to, row_count, final_seal_seq,
                    s3_uri, s3_object_lock_until, sha256_zstd_jsonl, signing_key_id, ed25519_signature)
                VALUES (?, ?, ?, ?, ?, ?, ?, decode(?, 'hex'), ?, decode(?, 'hex')) ON CONFLICT (partition_name) DO NOTHING
                SQL, [
                $manifest['partition_name'], $manifest['range_from'], $manifest['range_to'], $manifest['row_count'],
                $manifest['final_seal_seq'], $manifest['s3_uri'], $manifest['s3_object_lock_until'], $manifest['sha256_zstd_jsonl'],
                $manifest['signing_key_id'], $manifest['ed25519_signature'],
            ]);
        });
    }
}
