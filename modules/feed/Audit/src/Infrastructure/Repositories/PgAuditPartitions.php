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
    /** @var list<string> */
    private const array ALLOWED_MAINTENANCE_ROLES = ['feed_maintenance', 'feed_migrator', 'feed_owner'];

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

                $created = (string) $this->db->scalar(
                    'SELECT audit.ensure_partition_v1(?::date)',
                    [$partition->from->format('Y-m-d')],
                );
                if ($created !== $partition->name) {
                    throw new RuntimeException('Unexpected audit partition created: '.$created);
                }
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
            $this->fenceActiveTransactions($partition, requireManifest: false);
            $this->db->statement("ALTER TABLE audit.sys_audit_log DETACH PARTITION audit.{$partition->name} {$command}");
        }
    }

    public function drop(AuditPartition $partition): void
    {
        $this->requireMaintenance();
        if ($this->state($partition) === 'detached') {
            $this->requireOwnership($partition->name);
            $this->fenceActiveTransactions($partition, requireManifest: true);
            $this->db->statement("DROP TABLE IF EXISTS audit.{$partition->name} RESTRICT");
        }
    }

    private function fenceActiveTransactions(AuditPartition $partition, bool $requireManifest): void
    {
        $this->db->transaction(function () use ($partition, $requireManifest): void {
            $this->db->statement("SET LOCAL lock_timeout = '250ms'");
            if (!$this->db->scalar('SELECT pg_try_advisory_xact_lock(hashtextextended(?, 6405))', [$partition->name])) {
                throw new RuntimeException('Audit partition detach is already fenced by another worker.');
            }
            $blockingTx = (int) $this->db->scalar(<<<'SQL'
                SELECT count(*)
                FROM pg_catalog.pg_stat_activity
                WHERE pid <> pg_catalog.pg_backend_pid()
                  AND datname = pg_catalog.current_database()
                  AND state <> 'idle'
                  AND xact_start IS NOT NULL
                  AND xact_start < pg_catalog.clock_timestamp() - interval '30 seconds'
                SQL);
            if ($blockingTx > 0) {
                throw new RuntimeException('Active long-running transactions fence audit partition detach (S09).');
            }
            if (!$this->db->scalar(
                'SELECT audit.assert_partition_detachable_v1(?, interval \'35 days\', ?)',
                [$partition->name, $requireManifest],
            )) {
                throw new RuntimeException('Audit partition failed S12 detach preflight.');
            }
        });
    }

    private function requireOwnership(string $table): void
    {
        $qualified = 'audit.'.$table;
        $valid = (bool) $this->db->scalar(<<<'SQL'
            SELECT pg_catalog.pg_get_userbyid(relowner) = ANY(ARRAY['feed_owner', 'feed_migrator', 'feed_maintenance'])
               AND pg_catalog.has_table_privilege('feed_maintenance', oid, 'MAINTAIN')
            FROM pg_catalog.pg_class
            WHERE oid = pg_catalog.to_regclass(?)
            SQL, [$qualified]);
        if (!$valid) {
            throw new RuntimeException('Audit DDL requires feed_owner/feed_migrator ownership and MAINTAIN privilege for feed_maintenance.');
        }
    }

    private function requireMaintenance(): void
    {
        $user = $this->db->scalar('SELECT current_user');
        if (TransactionState::isOpen($this->db) || !in_array($user, self::ALLOWED_MAINTENANCE_ROLES, true)) {
            throw new RuntimeException('Audit partition maintenance requires a dedicated feed maintenance/owner role outside a transaction.');
        }
    }
}
