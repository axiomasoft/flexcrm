<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Audit\Infrastructure\Repositories;

use DateTimeImmutable;
use FlexChassis\Kernel\Database\TransactionState;
use FlexCrm\Modules\Audit\Application\Ports\AuditPartitions;
use FlexCrm\Modules\Audit\Domain\AuditPartition;
use Illuminate\Database\ConnectionInterface;
use RuntimeException;

final readonly class PgAuditPartitions implements AuditPartitions
{
    public function __construct(private ConnectionInterface $db) {}

    public function ensure(): void
    {
        $this->requireMaintenance();
        $this->requireOwnership('sys_audit_log');
        $this->createUpcoming();
    }

    public function createUpcoming(): void
    {
        $current = new DateTimeImmutable((string) $this->db->scalar(
            "SELECT to_char(clock_timestamp() AT TIME ZONE 'UTC', 'YYYY-MM-01')",
        ).'T00:00:00Z');

        for ($offset = 0; $offset <= 3; $offset++) {
            $partition = AuditPartition::forDate($current->modify("+{$offset} months"));
            if ($this->state($partition) === 'attached') {
                continue;
            }

            $this->db->transaction(function () use ($partition): void {
                $this->db->statement("SET LOCAL lock_timeout = '250ms'");
                if (!$this->db->scalar('SELECT pg_try_advisory_xact_lock(hashtextextended(?, 6401))', [$partition->name])) {
                    throw new RuntimeException('Audit partition creation is already in progress.');
                }
                $state = $this->state($partition);
                if ($state === 'attached') {
                    return;
                }
                if ($state !== 'missing') {
                    throw new RuntimeException('Audit partition exists outside the expected hierarchy.');
                }

                $name = $partition->name;
                $from = $partition->from->format(DATE_ATOM);
                $to = $partition->to->format(DATE_ATOM);
                $this->db->unprepared(<<<SQL
                    CREATE TABLE audit.{$name} PARTITION OF audit.sys_audit_log FOR VALUES FROM ('{$from}') TO ('{$to}');
                    ALTER TABLE audit.{$name} ENABLE ROW LEVEL SECURITY;
                    ALTER TABLE audit.{$name} FORCE ROW LEVEL SECURITY;
                    REVOKE ALL ON audit.{$name} FROM PUBLIC, comms_social_runtime, comms_social_worker;
                    GRANT SELECT ON audit.{$name} TO comms_social_maintenance;
                    CREATE POLICY audit_maintenance_read ON audit.{$name} FOR SELECT TO comms_social_maintenance
                        USING ((SELECT NULLIF(current_setting('flexcrm.account_id', true), '')::uuid) IS NOT NULL
                            AND (SELECT current_setting('flexcrm.company_mode', true)) = 'system');
                    CREATE TRIGGER trg_sys_audit_log_no_ud_statement BEFORE UPDATE OR DELETE ON audit.{$name}
                        FOR EACH STATEMENT EXECUTE FUNCTION audit.reject_audit_mutation();
                    CREATE TRIGGER trg_sys_audit_log_no_trunc BEFORE TRUNCATE ON audit.{$name}
                        FOR EACH STATEMENT EXECUTE FUNCTION audit.reject_audit_mutation();
                    SQL);
            });
        }
    }

    public function attached(): array
    {
        $rows = $this->db->select(<<<'SQL'
            SELECT child.relname FROM pg_inherits i
            JOIN pg_class child ON child.oid = i.inhrelid
            JOIN pg_namespace n ON n.oid = child.relnamespace
            WHERE i.inhparent = 'audit.sys_audit_log'::regclass
              AND n.nspname = 'audit' AND NOT i.inhdetachpending
            ORDER BY child.relname
            SQL);

        return array_map(static fn (object $row) => new AuditPartition($row->relname), $rows);
    }

    public function state(AuditPartition $partition): string
    {
        return (string) $this->db->scalar(<<<'SQL'
            SELECT CASE WHEN child IS NULL THEN 'missing'
                WHEN i.inhdetachpending THEN 'pending'
                WHEN i.inhparent = 'audit.sys_audit_log'::regclass THEN 'attached'
                WHEN i.inhparent IS NOT NULL THEN 'foreign'
                ELSE 'detached' END
            FROM (SELECT to_regclass(?) AS child) r
            LEFT JOIN pg_inherits i ON i.inhrelid = r.child
            SQL, ['audit.'.$partition->name]);
    }

    public function detach(AuditPartition $partition): void
    {
        $this->requireMaintenance();
        $state = $this->state($partition);
        $command = match ($state) {
            'attached' => 'CONCURRENTLY',
            'pending' => 'FINALIZE',
            'detached' => null,
            default => throw new RuntimeException('Audit partition cannot be detached.'),
        };
        if ($command !== null) {
            $this->requireOwnership('sys_audit_log');
            $this->requireOwnership($partition->name);
            $this->db->statement("ALTER TABLE audit.sys_audit_log DETACH PARTITION audit.{$partition->name} {$command}");
        }
    }

    public function drop(AuditPartition $partition): void
    {
        $this->requireMaintenance();
        if ($this->state($partition) === 'detached') {
            $this->requireOwnership($partition->name);
            $this->db->statement("DROP TABLE IF EXISTS audit.{$partition->name} RESTRICT");
        }
    }

    private function requireOwnership(string $table): void
    {
        if (!$this->db->scalar(<<<'SQL'
            SELECT pg_get_userbyid(relowner) = 'comms_social_maintenance' FROM pg_class WHERE oid = to_regclass(?)
            SQL, ['audit.'.$table])) {
            throw new RuntimeException('Audit DDL requires the relation to be owned by comms_social_maintenance.');
        }
    }

    private function requireMaintenance(): void
    {
        if (TransactionState::isOpen($this->db) || $this->db->scalar('SELECT current_user') !== 'comms_social_maintenance') {
            throw new RuntimeException('Audit partition maintenance requires its dedicated role outside a transaction.');
        }
    }
}
