<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Audit\Infrastructure\Repositories;

use Closure;
use DateTimeImmutable;
use FlexChassis\Kernel\Database\TransactionState;
use FlexCrm\Modules\Audit\Application\Ports\AuditPartitions;
use FlexCrm\Modules\Audit\Domain\AuditPartition;
use Illuminate\Database\ConnectionInterface;
use Ramsey\Uuid\Uuid;
use RuntimeException;

final readonly class PgAuditPartitions implements AuditPartitions
{
    /** @var list<string> */
    private const array ALLOWED_DDL_ROLES = ['feed_owner', 'feed_migrator'];

    public function __construct(private ConnectionInterface $db) {}

    public function ensure(): void
    {
        $this->requireDdlRole();
        $this->requireOwnership('sys_audit_log');
        $this->createUpcoming();
    }

    public function createUpcoming(): void
    {
        $role = $this->requireDdlRole();
        $current = new DateTimeImmutable((string) $this->db->scalar(
            "SELECT to_char(clock_timestamp() AT TIME ZONE 'UTC', 'YYYY-MM-01')",
        ).'T00:00:00Z');

        for ($offset = 0; $offset <= 3; $offset++) {
            $partition = AuditPartition::forDate($current->modify("+{$offset} months"));
            if ($this->state($partition) === 'attached') {
                continue;
            }

            $this->db->transaction(function () use ($partition, $role): void {
                $this->setLocalOwnerRole($role);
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
        $role = $this->requireDdlRole();
        $state = $this->state($partition);
        $command = match ($state) {
            'attached' => 'CONCURRENTLY',
            'pending' => 'FINALIZE',
            'detached' => null,
            default => throw new RuntimeException('Audit partition cannot be detached.'),
        };
        if ($command === null) {
            return;
        }

        $this->requireOwnership('sys_audit_log');
        $this->requireOwnership($partition->name);
        $claimToken = $this->claimAndFenceDetach($partition, $role);

        try {
            $this->runAsOwnerAutocommit($role, function () use ($partition, $claimToken): void {
                $active = (bool) $this->db->scalar(
                    'SELECT EXISTS (SELECT 1 FROM audit.sys_audit_partition_claims WHERE partition_name = ? AND claim_token = ?::uuid AND lease_until > pg_catalog.clock_timestamp())',
                    [$partition->name, $claimToken],
                );
                if (!$active) {
                    throw new RuntimeException('Audit partition detach claim expired before DDL.');
                }

                $currentState = $this->state($partition);
                $effectiveCommand = match ($currentState) {
                    'attached' => 'CONCURRENTLY',
                    'pending' => 'FINALIZE',
                    'detached' => null,
                    default => throw new RuntimeException('Audit partition state drifted before detach.'),
                };
                if ($effectiveCommand !== null) {
                    $this->db->statement("ALTER TABLE audit.sys_audit_log DETACH PARTITION audit.{$partition->name} {$effectiveCommand}");
                }
            });
        } finally {
            $this->releasePartitionClaim($partition, $claimToken, $role);
        }
    }

    public function drop(AuditPartition $partition): void
    {
        $role = $this->requireDdlRole();
        $this->db->transaction(function () use ($partition, $role): void {
            $this->setLocalOwnerRole($role);
            $this->db->statement("SET LOCAL lock_timeout = '250ms'");
            if (!$this->db->scalar('SELECT pg_try_advisory_xact_lock(hashtextextended(?, 6405))', [$partition->name])) {
                throw new RuntimeException('Audit partition drop is already fenced by another worker.');
            }
            if ($this->state($partition) !== 'detached') {
                return;
            }
            $this->requireOwnership($partition->name);
            $claimedByAnother = (bool) $this->db->scalar(
                'SELECT EXISTS (SELECT 1 FROM audit.sys_audit_partition_claims WHERE partition_name = ? AND lease_until > pg_catalog.clock_timestamp())',
                [$partition->name],
            );
            if ($claimedByAnother) {
                throw new RuntimeException('Audit partition has an active detach claim.');
            }
            $this->assertNotBlockedByLongTransactions();
            $this->assertDetachable($partition, requireManifest: true);
            $this->db->statement("DROP TABLE IF EXISTS audit.{$partition->name} RESTRICT");
        });
    }

    private function claimAndFenceDetach(AuditPartition $partition, string $role): string
    {
        $claimToken = Uuid::uuid7()->toString();

        return $this->db->transaction(function () use ($partition, $role, $claimToken): string {
            $this->setLocalOwnerRole($role);
            $this->db->statement("SET LOCAL lock_timeout = '250ms'");
            if (!$this->db->scalar('SELECT pg_try_advisory_xact_lock(hashtextextended(?, 6405))', [$partition->name])) {
                throw new RuntimeException('Audit partition detach is already fenced by another worker.');
            }
            $this->assertNotBlockedByLongTransactions();
            $this->assertDetachable($partition, requireManifest: false);

            $claimed = $this->db->scalar(<<<'SQL'
                INSERT INTO audit.sys_audit_partition_claims (partition_name, operation, claim_token, claimed_by, claimed_at, lease_until)
                VALUES (?, 'detach', ?::uuid, current_user, pg_catalog.clock_timestamp(), pg_catalog.clock_timestamp() + interval '10 minutes')
                ON CONFLICT (partition_name) DO UPDATE
                SET operation = EXCLUDED.operation,
                    claim_token = EXCLUDED.claim_token,
                    claimed_by = EXCLUDED.claimed_by,
                    claimed_at = EXCLUDED.claimed_at,
                    lease_until = EXCLUDED.lease_until
                WHERE audit.sys_audit_partition_claims.lease_until <= pg_catalog.clock_timestamp()
                RETURNING claim_token::text
                SQL, [$partition->name, $claimToken]);
            if (!is_string($claimed) || $claimed !== $claimToken) {
                throw new RuntimeException('Audit partition detach is already claimed by another worker.');
            }

            return $claimToken;
        });
    }

    private function releasePartitionClaim(AuditPartition $partition, string $claimToken, string $role): void
    {
        $this->db->transaction(function () use ($partition, $claimToken, $role): void {
            $this->setLocalOwnerRole($role);
            $this->db->delete(
                'DELETE FROM audit.sys_audit_partition_claims WHERE partition_name = ? AND claim_token = ?::uuid',
                [$partition->name, $claimToken],
            );
        });
    }

    private function assertNotBlockedByLongTransactions(): void
    {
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
    }

    private function assertDetachable(AuditPartition $partition, bool $requireManifest): void
    {
        if (!$this->db->scalar(
            'SELECT audit.assert_partition_detachable_v1(?, interval \'35 days\', ?)',
            [$partition->name, $requireManifest],
        )) {
            throw new RuntimeException('Audit partition failed S12 detach preflight.');
        }
    }

    private function runAsOwnerAutocommit(string $role, Closure $fn): void
    {
        $switched = $role === 'feed_migrator';
        if ($switched) {
            $this->db->statement('SET ROLE feed_owner');
        }
        $this->db->statement("SET lock_timeout = '250ms'");
        try {
            $fn();
        } finally {
            $this->db->statement('RESET lock_timeout');
            if ($switched) {
                $this->db->statement('RESET ROLE');
            }
        }
    }

    private function setLocalOwnerRole(string $role): void
    {
        if ($role === 'feed_migrator') {
            $this->db->statement('SET LOCAL ROLE feed_owner');
        }
    }

    private function requireOwnership(string $table): void
    {
        $qualified = 'audit.'.$table;
        $valid = (bool) $this->db->scalar(<<<'SQL'
            SELECT pg_catalog.pg_get_userbyid(relowner) = 'feed_owner'
               AND pg_catalog.has_table_privilege('feed_maintenance', oid, 'MAINTAIN')
            FROM pg_catalog.pg_class
            WHERE oid = pg_catalog.to_regclass(?)
            SQL, [$qualified]);
        if (!$valid) {
            throw new RuntimeException('Audit DDL requires feed_owner ownership and MAINTAIN privilege for feed_maintenance.');
        }
    }

    private function requireDdlRole(): string
    {
        $user = (string) $this->db->scalar('SELECT current_user');
        if (TransactionState::isOpen($this->db) || !in_array($user, self::ALLOWED_DDL_ROLES, true)) {
            throw new RuntimeException('Audit partition DDL requires feed_owner or feed_migrator outside a transaction.');
        }
        if ($user === 'feed_migrator' && !(bool) $this->db->scalar("SELECT pg_catalog.pg_has_role('feed_migrator', 'feed_owner', 'MEMBER')")) {
            throw new RuntimeException('feed_migrator must inherit feed_owner to run audit partition DDL.');
        }

        return $user;
    }
}
