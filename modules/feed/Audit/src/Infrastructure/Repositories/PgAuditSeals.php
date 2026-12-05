<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Audit\Infrastructure\Repositories;

use FlexChassis\Kernel\Database\TenantSqlTransaction;
use FlexChassis\Kernel\Scope\ScopeContext;
use FlexCrm\Modules\Audit\Application\Ports\AuditSeals;
use FlexCrm\Modules\Audit\Domain\AuditCursor;
use FlexCrm\Modules\Audit\Domain\AuditPartition;
use Illuminate\Database\ConnectionInterface;
use RuntimeException;

final readonly class PgAuditSeals implements AuditSeals
{
    private const LOCK = 'SELECT pg_try_advisory_xact_lock(6403)';

    public function __construct(private ConnectionInterface $db) {}

    public function pending(ScopeContext $scope): ?array
    {
        return TenantSqlTransaction::readOnly($this->db, $scope, function (): ?array {
            $value = $this->db->scalar('SELECT plan::text FROM audit.sys_audit_seal_intent WHERE singleton');

            return $value === null ? null : json_decode($value, true, flags: JSON_THROW_ON_ERROR);
        });
    }

    public function latestChainHash(ScopeContext $scope): string
    {
        return TenantSqlTransaction::readOnly($this->db, $scope, fn () => $this->head());
    }

    public function latestPartition(ScopeContext $scope): ?string
    {
        return TenantSqlTransaction::readOnly($this->db, $scope, function (): ?string {
            $name = $this->db->scalar(
                'SELECT partition_name FROM audit.audit_merkle_roots ORDER BY seal_seq DESC LIMIT 1',
            );

            return is_string($name) && $name !== '' ? $name : null;
        });
    }

    public function cursor(ScopeContext $scope, AuditPartition $partition): AuditCursor
    {
        return TenantSqlTransaction::readOnly($this->db, $scope, function () use ($partition): AuditCursor {
            $row = $this->db->selectOne(<<<'SQL'
                SELECT tx_id_max::text AS tx_id, seq_max::text AS seq FROM audit.audit_merkle_roots
                WHERE partition_name = ? ORDER BY seal_seq DESC LIMIT 1
                SQL, [$partition->name]);

            return $row === null ? new AuditCursor() : AuditCursor::after((array) $row);
        });
    }

    public function stage(ScopeContext $scope, array $plan): bool
    {
        return TenantSqlTransaction::run($this->db, $scope, function () use ($plan): bool {
            if (!$this->db->scalar(self::LOCK) || !hash_equals($this->head(), $plan['head']['prev_chain_hash'])) {
                return false;
            }

            return $this->db->affectingStatement(
                'INSERT INTO audit.sys_audit_seal_intent (plan) VALUES (?::jsonb) ON CONFLICT DO NOTHING',
                [json_encode($plan, JSON_THROW_ON_ERROR)],
            ) === 1;
        });
    }

    public function stagedSignature(ScopeContext $scope, array $plan, ?array $signature = null): ?array
    {
        return TenantSqlTransaction::run($this->db, $scope, function () use ($plan, $signature): ?array {
            $json = json_encode($plan, JSON_THROW_ON_ERROR);
            if ($signature !== null) {
                if (!$this->db->scalar(self::LOCK)) {
                    return null;
                }
                $this->db->update('UPDATE audit.sys_audit_seal_intent SET signature = ?::jsonb WHERE plan = ?::jsonb AND signature IS NULL',
                    [json_encode($signature, JSON_THROW_ON_ERROR), $json]);
            }
            $stored = $this->db->scalar('SELECT signature::text FROM audit.sys_audit_seal_intent WHERE plan = ?::jsonb', [$json]);

            return $stored === null ? null : json_decode($stored, true, flags: JSON_THROW_ON_ERROR);
        });
    }

    public function finish(ScopeContext $scope, array $plan, array $signature, string $anchor, array $members): bool
    {
        return TenantSqlTransaction::run($this->db, $scope, function () use ($plan, $signature, $anchor, $members): bool {
            if (!$this->db->scalar(self::LOCK)) {
                return false;
            }
            $json = json_encode($plan, JSON_THROW_ON_ERROR);
            if (!$this->db->scalar('SELECT EXISTS (SELECT 1 FROM audit.sys_audit_seal_intent WHERE plan = ?::jsonb)', [$json])) {
                return false;
            }
            $head = $plan['head'];
            $seal = $this->db->scalar(<<<'SQL'
                INSERT INTO audit.audit_merkle_roots
                (partition_name, tx_id_min, tx_id_max, seq_min, seq_max, leaf_count, merkle_root, prev_chain_hash,
                    chain_hash, signing_key_id, ed25519_signature, external_anchor_ref)
                VALUES (?, ?::xid8, ?::xid8, ?, ?, ?, decode(?, 'hex'), decode(?, 'hex'), decode(?, 'hex'), ?, decode(?, 'hex'), ?)
                RETURNING seal_seq
                SQL, [
                $head['partition_name'], $head['tx_id_min'], $head['tx_id_max'], $head['seq_min'], $head['seq_max'],
                $head['leaf_count'], $head['merkle_root'], $head['prev_chain_hash'], $head['chain_hash'],
                $signature['signing_key_id'], $signature['ed25519_signature'], $anchor,
            ]);
            $inserted = $this->db->affectingStatement(<<<'SQL'
                INSERT INTO audit.audit_merkle_members (event_id, created_at, company_id, seal_seq, leaf_index, inclusion_path)
                SELECT event_id, created_at, company_id, ?, leaf_index, inclusion_path
                FROM jsonb_to_recordset(?::jsonb) AS m(event_id uuid, created_at timestamptz, company_id uuid,
                    leaf_index integer, inclusion_path jsonb)
                SQL, [$seal, json_encode($members, JSON_THROW_ON_ERROR)]);
            if ($inserted !== $head['leaf_count'] || $this->db->delete('DELETE FROM audit.sys_audit_seal_intent WHERE singleton') !== 1) {
                throw new RuntimeException('Audit seal could not be finalized atomically.');
            }

            return true;
        });
    }

    public function proof(ScopeContext $scope, string $eventId, string $createdAt): ?array
    {
        return TenantSqlTransaction::readOnly($this->db, $scope, function () use ($scope, $eventId, $createdAt): ?array {
            $row = $this->db->selectOne(<<<'SQL'
                SELECT r.seal_seq::text, r.partition_name, r.tx_id_min::text, r.tx_id_max::text,
                    r.seq_min::text, r.seq_max::text, r.leaf_count, encode(r.merkle_root, 'hex') AS merkle_root,
                    encode(r.prev_chain_hash, 'hex') AS prev_chain_hash, encode(r.chain_hash, 'hex') AS chain_hash,
                    r.signing_key_id, encode(r.ed25519_signature, 'hex') AS ed25519_signature, r.external_anchor_ref,
                    r.sealed_at, m.leaf_index, m.inclusion_path::text
                FROM audit.audit_merkle_members m JOIN audit.audit_merkle_roots r USING (seal_seq)
                WHERE m.event_id = ? AND m.created_at = ?::timestamptz
                SQL, [$eventId, $createdAt]);
            if ($row === null) {
                return null;
            }
            $head = ['account_id' => $scope->accountId] + (array) $row;
            $head['leaf_count'] = (int) $row->leaf_count;
            $head['leaf_index'] = (int) $row->leaf_index;
            $head['inclusion_path'] = json_decode($row->inclusion_path, true, flags: JSON_THROW_ON_ERROR);

            return $head;
        });
    }

    private function head(): string
    {
        return $this->db->scalar("SELECT encode(chain_hash, 'hex') FROM audit.audit_merkle_roots ORDER BY seal_seq DESC LIMIT 1")
            ?? str_repeat('0', 64);
    }
}
