<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Provisioning\Infrastructure\Provisioning;

use DateTimeImmutable;
use DateTimeZone;
use FlexCrm\Modules\Provisioning\Domain\ClusterRoleCatalog;
use InvalidArgumentException;
use PDO;
use RuntimeException;

/**
 * Manages PG 19 range partitions across the 5 canonical partitioned tenant tables (`ADR-N34`, `S09`, `S12`):
 * 1. `sales.crm_timeline_entries` (or `crm.crm_timeline_entries`)
 * 2. `audit.sys_audit_log` (or `audit.audit_log`)
 * 3. `integration.events`
 * 4. `integration.deliveries`
 * 5. `ai_pxm.cllm_metering_records`
 */
final readonly class PartitionLifecycleManager
{
    /**
     * Canonical partitioned table definitions: logical key => [candidate schema.table pairs, owner role, maintenance role].
     *
     * @var array<string, array{candidates: list<array{0: string, 1: string}>, owner: string, maintenance: string}>
     */
    public const array PARTITIONED_TABLES = [
        'timeline_entries' => [
            'candidates' => [['sales', 'crm_timeline_entries'], ['crm', 'crm_timeline_entries']],
            'owner' => 'crm_core_owner',
            'maintenance' => 'crm_core_maintenance',
        ],
        'audit_log' => [
            'candidates' => [['audit', 'sys_audit_log'], ['audit', 'audit_log']],
            'owner' => 'feed_owner',
            'maintenance' => 'feed_maintenance',
        ],
        'integration_events' => [
            'candidates' => [['integration', 'events']],
            'owner' => 'feed_owner',
            'maintenance' => 'feed_maintenance',
        ],
        'integration_deliveries' => [
            'candidates' => [['integration', 'deliveries']],
            'owner' => 'feed_owner',
            'maintenance' => 'feed_maintenance',
        ],
        'ai_metering_records' => [
            'candidates' => [['ai_pxm', 'cllm_metering_records']],
            'owner' => 'ai_gateway_owner',
            'maintenance' => 'ai_gateway_maintenance',
        ],
    ];

    /**
     * Step 4 of `flexcrm:template:build`: ensures monthly partitions exist from current month through `+$monthsAhead`.
     *
     * @return array<string, list<string>>  map of `schema.table` => created/verified partition names
     */
    public function ensureFuturePartitions(
        PDO $pdo,
        int $monthsAhead = 3,
        ?DateTimeImmutable $anchor = null,
    ): array {
        if ($monthsAhead < 1 || $monthsAhead > 24) {
            throw new InvalidArgumentException("monthsAhead must be between 1 and 24; got {$monthsAhead}.");
        }

        $baseMonth = ($anchor ?? new DateTimeImmutable('now', new DateTimeZone('UTC')))
            ->setTimezone(new DateTimeZone('UTC'))
            ->modify('first day of this month')
            ->setTime(0, 0, 0);

        $ensured = [];

        foreach (self::PARTITIONED_TABLES as $spec) {
            $resolved = $this->resolveExistingPartitionedParent($pdo, $spec['candidates']);
            if ($resolved === null) {
                continue;
            }

            [$schema, $table] = $resolved;
            $qualifiedParent = $schema.'.'.$table;
            $ensured[$qualifiedParent] = [];

            for ($offset = 0; $offset <= $monthsAhead; $offset++) {
                $monthStart = $baseMonth->modify("+{$offset} months");
                $monthEnd = $monthStart->modify('+1 month');
                $partitionName = $table.'_p'.$monthStart->format('Y_m');

                if ($schema === 'audit' && $this->functionExists($pdo, 'audit.ensure_partition_v1(date)')) {
                    $stmt = $pdo->prepare('SELECT audit.ensure_partition_v1(?::date)');
                    $stmt->execute([$monthStart->format('Y-m-d')]);
                    $ensured[$qualifiedParent][] = $partitionName;
                    continue;
                }

                $this->ensureMonthlyPartition(
                    pdo: $pdo,
                    schema: $schema,
                    parentTable: $table,
                    partitionName: $partitionName,
                    fromIso: $monthStart->format('Y-m-d\T00:00:00+00:00'),
                    toIso: $monthEnd->format('Y-m-d\T00:00:00+00:00'),
                    ownerRole: $spec['owner'],
                    maintenanceRole: $spec['maintenance'],
                );
                $ensured[$qualifiedParent][] = $partitionName;
            }
        }

        return $ensured;
    }

    /**
     * Non-transactional `DETACH PARTITION ... CONCURRENTLY` for expired partitions (`S09`, `S12`).
     * Finalizes any pending detach first and checks `audit.assert_partition_detachable_v1()` for audit tables.
     *
     * @return list<string>
     */
    public function detachExpiredPartitions(
        PDO $migratorPdo,
        string $schema,
        string $parentTable,
        string $ownerRole,
        int $pitrWindowDays = 35,
    ): array {
        if ($migratorPdo->inTransaction()) {
            throw new RuntimeException('DETACH PARTITION CONCURRENTLY must run outside a transaction (SQLSTATE 25001).');
        }
        if ($pitrWindowDays < 1) {
            throw new InvalidArgumentException("pitrWindowDays must be >= 1; got {$pitrWindowDays}.");
        }

        $qSchema = ClusterRoleCatalog::quoteIdent($schema);
        $qParent = ClusterRoleCatalog::quoteIdent($parentTable);
        $qOwner = ClusterRoleCatalog::quoteIdent($ownerRole);

        // 1. Finalize any interrupted CONCURRENTLY detach (`inhdetachpending = true`).
        $pendingStmt = $migratorPdo->prepare(<<<'SQL'
            SELECT c.relname
              FROM pg_catalog.pg_inherits i
              JOIN pg_catalog.pg_class c ON c.oid = i.inhrelid
              JOIN pg_catalog.pg_class p ON p.oid = i.inhparent
              JOIN pg_catalog.pg_namespace n ON n.oid = p.relnamespace
             WHERE n.nspname = ? AND p.relname = ? AND i.inhdetachpending = true
             ORDER BY c.relname COLLATE "C"
            SQL);
        $pendingStmt->execute([$schema, $parentTable]);
        $pendingNames = $pendingStmt->fetchAll(PDO::FETCH_COLUMN);

        $detached = [];
        $migratorPdo->exec("SET ROLE {$qOwner}");
        try {
            foreach ($pendingNames as $pending) {
                $qPart = ClusterRoleCatalog::quoteIdent((string) $pending);
                $migratorPdo->exec("ALTER TABLE {$qSchema}.{$qParent} DETACH PARTITION {$qSchema}.{$qPart} FINALIZE");
                $detached[] = (string) $pending;
            }

            // 2. Discover candidate monthly partitions strictly older than PITR horizon.
            $cutoff = (new DateTimeImmutable('now', new DateTimeZone('UTC')))
                ->modify("-{$pitrWindowDays} days");
            $partStmt = $migratorPdo->prepare(<<<'SQL'
                SELECT c.relname
                  FROM pg_catalog.pg_inherits i
                  JOIN pg_catalog.pg_class c ON c.oid = i.inhrelid
                  JOIN pg_catalog.pg_class p ON p.oid = i.inhparent
                  JOIN pg_catalog.pg_namespace n ON n.oid = p.relnamespace
                 WHERE n.nspname = ? AND p.relname = ? AND NOT i.inhdetachpending
                 ORDER BY c.relname COLLATE "C"
                SQL);
            $partStmt->execute([$schema, $parentTable]);
            $parts = $partStmt->fetchAll(PDO::FETCH_COLUMN);

            foreach ($parts as $part) {
                $partName = (string) $part;
                if (preg_match('/_p([0-9]{4})_([0-9]{2})\z/', $partName, $match) !== 1) {
                    continue;
                }
                $upperBound = new DateTimeImmutable(sprintf('%s-%s-01T00:00:00+00:00', $match[1], $match[2]));
                $upperBound = $upperBound->modify('+1 month');
                if ($upperBound >= $cutoff) {
                    continue;
                }

                if ($schema === 'audit' && $this->functionExists($migratorPdo, 'audit.assert_partition_detachable_v1(text, interval)')) {
                    $guard = $migratorPdo->prepare("SELECT audit.assert_partition_detachable_v1(?, (? || ' days')::interval)");
                    $guard->execute([$partName, (string) $pitrWindowDays]);
                }

                $qPart = ClusterRoleCatalog::quoteIdent($partName);
                $migratorPdo->exec("ALTER TABLE {$qSchema}.{$qParent} DETACH PARTITION {$qSchema}.{$qPart} CONCURRENTLY");
                $detached[] = $partName;
            }
        } finally {
            $migratorPdo->exec('RESET ROLE');
        }

        return $detached;
    }

    /**
     * @param  list<array{0: string, 1: string}>  $candidates
     * @return array{0: string, 1: string}|null
     */
    private function resolveExistingPartitionedParent(PDO $pdo, array $candidates): ?array
    {
        $stmt = $pdo->prepare(<<<'SQL'
            SELECT 1
              FROM pg_catalog.pg_class c
              JOIN pg_catalog.pg_namespace n ON n.oid = c.relnamespace
             WHERE n.nspname = ? AND c.relname = ? AND c.relkind = 'p'
            SQL);

        foreach ($candidates as [$schema, $table]) {
            $stmt->execute([$schema, $table]);
            if ($stmt->fetchColumn() !== false) {
                return [$schema, $table];
            }
        }

        return null;
    }

    private function ensureMonthlyPartition(
        PDO $pdo,
        string $schema,
        string $parentTable,
        string $partitionName,
        string $fromIso,
        string $toIso,
        string $ownerRole,
        string $maintenanceRole,
    ): void {
        $existsStmt = $pdo->prepare(<<<'SQL'
            SELECT 1
              FROM pg_catalog.pg_class c
              JOIN pg_catalog.pg_namespace n ON n.oid = c.relnamespace
             WHERE n.nspname = ? AND c.relname = ?
            SQL);
        $existsStmt->execute([$schema, $partitionName]);
        if ($existsStmt->fetchColumn() !== false) {
            return;
        }

        $qSchema = ClusterRoleCatalog::quoteIdent($schema);
        $qParent = ClusterRoleCatalog::quoteIdent($parentTable);
        $qPart = ClusterRoleCatalog::quoteIdent($partitionName);
        $qOwner = ClusterRoleCatalog::quoteIdent($ownerRole);
        $qMaint = ClusterRoleCatalog::quoteIdent($maintenanceRole);
        $fromQuoted = $pdo->quote($fromIso);
        $toQuoted = $pdo->quote($toIso);

        $pdo->exec(<<<SQL
            CREATE TABLE IF NOT EXISTS {$qSchema}.{$qPart}
                PARTITION OF {$qSchema}.{$qParent}
                FOR VALUES FROM ({$fromQuoted}) TO ({$toQuoted});
            ALTER TABLE {$qSchema}.{$qPart} OWNER TO {$qOwner};
            ALTER TABLE {$qSchema}.{$qPart} ENABLE ROW LEVEL SECURITY;
            ALTER TABLE {$qSchema}.{$qPart} FORCE ROW LEVEL SECURITY;
            REVOKE ALL ON TABLE {$qSchema}.{$qPart} FROM PUBLIC;
            GRANT MAINTAIN ON TABLE {$qSchema}.{$qPart} TO {$qMaint};
            SQL);
    }

    private function functionExists(PDO $pdo, string $signature): bool
    {
        $stmt = $pdo->prepare('SELECT pg_catalog.to_regprocedure(?) IS NOT NULL');
        $stmt->execute([$signature]);

        return in_array($stmt->fetchColumn(), [true, 't', 1, '1'], true);
    }
}
