<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Provisioning\Infrastructure\Provisioning;

use DateTimeImmutable;
use DateTimeZone;
use FlexChassis\Outbox\Schema\PartitionMaintainer;
use FlexCrm\Modules\Provisioning\Domain\ClusterRoleCatalog;
use Illuminate\Database\PostgresConnection;
use InvalidArgumentException;
use PDO;
use RuntimeException;

/** Prepares the outbox's daily UTC ranges and the domain-owned monthly ranges. */
final readonly class PartitionLifecycleManager
{
    /**
     * Canonical partitioned table definitions: logical key => [candidate schema.table pairs, owner role, maintenance role].
     *
     * @var array<string, array{candidates: list<array{0: string, 1: string}>, owner: string, maintenance: string}>
     */
    public const array PARTITIONED_TABLES = [
        'timeline_entries' => [
            'candidates' => [['sales', 'timeline_entries'], ['sales', 'crm_timeline_entries'], ['crm', 'crm_timeline_entries']],
            'owner' => 'crm_core_owner',
            'maintenance' => 'crm_core_maintenance',
        ],
        'audit_log' => [
            'candidates' => [['audit', 'sys_audit_log'], ['audit', 'audit_log']],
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

        $utc = new DateTimeZone('UTC');
        $day = ($anchor ?? new DateTimeImmutable('now', $utc))->setTimezone($utc)->setTime(0, 0);
        $baseMonth = $day->modify('first day of this month');
        $ensured = [];
        $outbox = new PartitionMaintainer();
        $connection = new PostgresConnection($pdo);
        $ranges = [];
        // Pre-create daily outbox leaves across the same horizon as monthly domains.
        // On the first days of a month keep the package's late-event window as well.
        $start = min($baseMonth, $day->modify('-3 days'));
        $end = $baseMonth->modify('+'.($monthsAhead + 1).' months');
        while ($start < $end) {
            $count = min(90, (int) $start->diff($end)->days);
            $outbox->ensureDailyPartitions($connection, $start, daysBefore: 0, daysAhead: $count - 1, ownerRole: 'feed_owner');
            for ($offset = 0; $offset < $count; $offset++) {
                $date = $start->modify("+{$offset} days");
                foreach (['events', 'deliveries'] as $parent) {
                    $leaf = $parent.'_p'.$date->format('Y_m_d');
                    $ensured['integration.'.$parent][] = $leaf;
                    $ranges[] = ['integration', $parent, $leaf, $date->format(DATE_ATOM), $date->modify('+1 day')->format(DATE_ATOM)];
                }
            }
            $start = $start->modify("+{$count} days");
        }

        foreach (self::PARTITIONED_TABLES as $domain => $spec) {
            $resolved = $this->resolveExistingPartitionedParent($pdo, $spec['candidates']);
            if ($resolved === null) {
                // Current manifests place ControLLM metering in Central. Older tenant
                // installations may still carry a partitioned ai_pxm metering parent.
                if ($domain === 'ai_metering_records') {
                    continue;
                }
                throw new RuntimeException("Missing required partitioned parent for {$domain}.");
            }

            [$schema, $table] = $resolved;
            $qualifiedParent = $schema.'.'.$table;
            $ensured[$qualifiedParent] = [];

            for ($offset = 0; $offset <= $monthsAhead; $offset++) {
                $monthStart = $baseMonth->modify("+{$offset} months");
                $monthEnd = $monthStart->modify('+1 month');
                $partitionName = $qualifiedParent === 'sales.timeline_entries'
                    ? 'timeline_entries_y'.$monthStart->format('Y').'m'.$monthStart->format('m')
                    : $table.'_p'.$monthStart->format('Y_m');

                if ($schema === 'audit' && $this->functionExists($pdo, 'audit.ensure_partition_v1(date)')) {
                    $stmt = $pdo->prepare('SELECT audit.ensure_partition_v1(?::date)');
                    $stmt->execute([$monthStart->format('Y-m-d')]);
                    $partitionName = (string) $stmt->fetchColumn();
                } else {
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
                }
                $ranges[] = [$schema, $table, $partitionName, $monthStart->format(DATE_ATOM), $monthEnd->format(DATE_ATOM)];
                $ensured[$qualifiedParent][] = $partitionName;
            }
        }

        $this->assertAttachedRanges($pdo, $ranges);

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
        $qSchema = ClusterRoleCatalog::quoteIdent($schema);
        $qParent = ClusterRoleCatalog::quoteIdent($parentTable);
        $qPart = ClusterRoleCatalog::quoteIdent($partitionName);
        $qOwner = ClusterRoleCatalog::quoteIdent($ownerRole);
        $qMaint = ClusterRoleCatalog::quoteIdent($maintenanceRole);
        $fromQuoted = $pdo->quote($fromIso);
        $toQuoted = $pdo->quote($toIso);

        $attached = $pdo->prepare('SELECT inhparent::regclass = to_regclass(?) FROM pg_catalog.pg_inherits WHERE inhrelid = to_regclass(?)');
        $attached->execute([$schema.'.'.$parentTable, $schema.'.'.$partitionName]);
        $parentMatches = $attached->fetchColumn();
        if (ClusterRoleCatalog::asBool($parentMatches)) {
            return;
        }

        $pdo->exec(<<<SQL
            CREATE TABLE {$qSchema}.{$qPart}
                PARTITION OF {$qSchema}.{$qParent}
                FOR VALUES FROM ({$fromQuoted}) TO ({$toQuoted});
            ALTER TABLE {$qSchema}.{$qPart} OWNER TO {$qOwner};
            ALTER TABLE {$qSchema}.{$qPart} ENABLE ROW LEVEL SECURITY;
            ALTER TABLE {$qSchema}.{$qPart} FORCE ROW LEVEL SECURITY;
            REVOKE ALL ON TABLE {$qSchema}.{$qPart} FROM PUBLIC;
            GRANT MAINTAIN ON TABLE {$qSchema}.{$qPart} TO {$qMaint};
            SQL);
    }

    /** @param list<array{string, string, string, string, string}> $ranges */
    private function assertAttachedRanges(PDO $pdo, array $ranges): void
    {
        $stmt = $pdo->prepare(<<<'SQL'
            WITH expected AS (
                SELECT item->>0 AS schema_name, item->>1 AS parent_name, item->>2 AS leaf,
                       (item->>3)::timestamptz AS starts, (item->>4)::timestamptz AS ends
                  FROM jsonb_array_elements(?::jsonb) item
            ), actual AS (
                SELECT e.*, i.inhparent, to_regclass(format('%I.%I', e.schema_name, e.parent_name)) AS parent,
                       regexp_match(pg_get_expr(c.relpartbound, c.oid), '^FOR VALUES FROM \(''([^'']+)''\) TO \(''([^'']+)''\)$') AS bounds
                  FROM expected e
                  LEFT JOIN pg_catalog.pg_class c ON c.oid = to_regclass(format('%I.%I', e.schema_name, e.leaf))
                  LEFT JOIN pg_catalog.pg_inherits i ON i.inhrelid = c.oid AND NOT i.inhdetachpending
            )
            SELECT schema_name || '.' || leaf FROM actual
             WHERE inhparent IS DISTINCT FROM parent OR bounds IS NULL
                OR bounds[1]::timestamptz <> starts OR bounds[2]::timestamptz <> ends
             ORDER BY schema_name, leaf LIMIT 1
            SQL);
        $stmt->execute([json_encode($ranges, JSON_THROW_ON_ERROR)]);
        $invalid = $stmt->fetchColumn();
        if ($invalid !== false) {
            throw new RuntimeException("Unexpected partition parent or UTC range for {$invalid}.");
        }
    }

    private function functionExists(PDO $pdo, string $signature): bool
    {
        $stmt = $pdo->prepare('SELECT pg_catalog.to_regprocedure(?) IS NOT NULL');
        $stmt->execute([$signature]);

        return in_array($stmt->fetchColumn(), [true, 't', 1, '1'], true);
    }
}
