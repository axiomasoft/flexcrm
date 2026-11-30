<?php

declare(strict_types=1);

namespace FlexChassis\Outbox\Database\Migrations;

use DateTimeImmutable;
use DateTimeZone;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use LogicException;

if (! class_exists(IntegrationSchemaInstaller::class, false)) {
    /**
     * Reusable single-transaction PostgreSQL 19 installer and maintenance helper for the
     * product-neutral `integration` outbox schema across Plane 1 and Plane 2 databases.
     *
     * Invariants enforced:
     * - Daily range-partitioned `events` and `deliveries` without any fallback catch-all partition.
     * - Zero session advisory locks anywhere in DDL or routines.
     * - Every SECURITY DEFINER routine pins `search_path = pg_catalog, <schema>, pg_temp`,
     *   transfers ownership inside 1 TX, revokes PUBLIC EXECUTE, and grants narrowly.
     */
    final class IntegrationSchemaInstaller
    {
        public const int MAX_ATTEMPTS = 12;

        private const string IDENTIFIER_PATTERN = '/\A[a-z_][a-z0-9_]{0,62}\z/';

        private const string CELL_PATTERN = '/\A[a-z][a-z0-9-]{1,62}\z/';

        /** @var array<string, string> */
        public const array DEFAULT_ROLE_TO_CELL_MAP = [
            'cp_runtime' => 'control-plane',
            'cp_worker' => 'control-plane',
            'crm_core_runtime' => 'crm-core',
            'crm_core_worker' => 'crm-core',
            'office_files_runtime' => 'office-files',
            'office_files_worker' => 'office-files',
            'comms_social_runtime' => 'comms-social',
            'comms_social_worker' => 'comms-social',
            'ai_gateway_runtime' => 'ai-gateway',
            'ai_gateway_worker' => 'ai-gateway',
        ];

        /**
         * Installs the complete `integration` schema, daily partitions, and SECURITY DEFINER routines
         * inside a single database transaction.
         *
         * @param  array<string, string>|null  $roleToCellMap
         * @param  list<string>  $executeRoles  Publisher roles.
         * @param  list<string>  $workerRoles
         * @param  list<string>  $operatorRoles
         * @param  list<string>  $utilityReadRoles
         */
        public function install(
            ConnectionInterface $db,
            string $schema = 'integration',
            ?string $ownerRole = null,
            ?array $roleToCellMap = null,
            array $executeRoles = [],
            array $utilityReadRoles = [],
            ?string $migratorRole = null,
            ?string $maintenanceRole = null,
            ?DateTimeImmutable $anchorUtc = null,
            int $daysBefore = 3,
            int $daysAhead = 7,
            array $workerRoles = [],
            array $operatorRoles = [],
        ): void {
            $sql = $this->installSql(
                schema: $schema,
                ownerRole: $ownerRole,
                roleToCellMap: $roleToCellMap,
                executeRoles: $executeRoles,
                workerRoles: $workerRoles,
                operatorRoles: $operatorRoles,
                utilityReadRoles: $utilityReadRoles,
                migratorRole: $migratorRole,
                maintenanceRole: $maintenanceRole,
                anchorUtc: $anchorUtc,
                daysBefore: $daysBefore,
                daysAhead: $daysAhead,
            );

            if ($db->transactionLevel() === 0) {
                $db->transaction(static function (ConnectionInterface $tx) use ($sql): void {
                    $tx->unprepared($sql);
                });

                return;
            }

            $db->unprepared($sql);
        }

        /**
         * Builds deterministic single-transaction DDL + SECURITY DEFINER installation SQL.
         *
         * @param  array<string, string>|null  $roleToCellMap
         * @param  list<string>  $executeRoles  Publisher roles.
         * @param  list<string>  $workerRoles
         * @param  list<string>  $operatorRoles
         * @param  list<string>  $utilityReadRoles
         */
        public function installSql(
            string $schema = 'integration',
            ?string $ownerRole = null,
            ?array $roleToCellMap = null,
            array $executeRoles = [],
            array $utilityReadRoles = [],
            ?string $migratorRole = null,
            ?string $maintenanceRole = null,
            ?DateTimeImmutable $anchorUtc = null,
            int $daysBefore = 3,
            int $daysAhead = 7,
            array $workerRoles = [],
            array $operatorRoles = [],
        ): string {
            self::assertIdentifier($schema, 'schema');
            if ($ownerRole !== null) {
                self::assertIdentifier($ownerRole, 'ownerRole');
            }
            if ($migratorRole !== null) {
                self::assertIdentifier($migratorRole, 'migratorRole');
            }
            if ($maintenanceRole !== null) {
                self::assertIdentifier($maintenanceRole, 'maintenanceRole');
            }

            $map = $roleToCellMap ?? self::DEFAULT_ROLE_TO_CELL_MAP;
            if ($map === []) {
                throw new InvalidArgumentException('roleToCellMap cannot be empty.');
            }
            foreach ($map as $role => $cell) {
                self::assertIdentifier($role, 'roleToCellMap key');
                self::assertCellName($cell);
            }

            foreach (array_merge($executeRoles, $workerRoles, $operatorRoles) as $role) {
                self::assertIdentifier($role, 'executeRole');
            }
            foreach ($utilityReadRoles as $role) {
                self::assertIdentifier($role, 'utilityReadRole');
            }

            $qSchema = self::quoteIdent($schema);
            $anchor = ($anchorUtc ?? new DateTimeImmutable('now', new DateTimeZone('UTC')))
                ->setTimezone(new DateTimeZone('UTC'))
                ->setTime(0, 0, 0);

            $partitionSql = $this->buildDailyPartitionsSql($schema, $anchor, $daysBefore, $daysAhead, $ownerRole);
            $caseBranches = $this->buildSessionUserCaseSql($map);
            $routinesSql = $this->buildRoutinesSql($qSchema, $caseBranches);
            $ownershipAndGrantsSql = $this->buildOwnershipAndGrantsSql(
                qSchema: $qSchema,
                ownerRole: $ownerRole,
                executeRoles: $executeRoles,
                workerRoles: $workerRoles,
                operatorRoles: $operatorRoles,
                utilityReadRoles: $utilityReadRoles,
                migratorRole: $migratorRole,
                maintenanceRole: $maintenanceRole,
            );

            return <<<SQL
CREATE SCHEMA IF NOT EXISTS {$qSchema};

CREATE TABLE IF NOT EXISTS {$qSchema}.events (
    event_id uuid NOT NULL,
    event_type text NOT NULL CHECK (event_type ~ '^[a-z][a-z0-9_]*\.[a-z][a-z0-9_.]*$'),
    schema_version integer NOT NULL DEFAULT 1 CHECK (schema_version >= 1),
    occurred_at timestamptz(6) NOT NULL DEFAULT pg_catalog.clock_timestamp(),
    producer_cell text NOT NULL CHECK (producer_cell ~ '^[a-z][a-z0-9-]{1,62}$'),
    routing_scope text NOT NULL CHECK (routing_scope IN ('intra_account', 'cross_plane')),
    account_id uuid NOT NULL,
    company_id uuid NULL,
    origin_scope_type text NOT NULL CHECK (origin_scope_type IN ('control_plane', 'account', 'company', 'department', 'entity', 'vertical')),
    origin_scope_id varchar(128) NOT NULL CHECK (origin_scope_id ~ '^[A-Za-z0-9:._-]{1,128}$'),
    actor_type text NOT NULL CHECK (actor_type IN ('human', 'system', 'ai_agent', 'anonymous')),
    actor_id uuid NULL,
    active_role_id uuid NULL,
    stream_key varchar(191) NOT NULL CHECK (pg_catalog.char_length(stream_key) BETWEEN 1 AND 191),
    stream_seq bigint NOT NULL CHECK (stream_seq >= 1),
    revision bigint NOT NULL DEFAULT 0 CHECK (revision >= 0),
    payload_jcs jsonb NOT NULL,
    payload_digest varchar(96) NOT NULL CHECK (payload_digest ~ '^jcs-sha256-v1:[0-9a-f]{64}$'),
    traceparent varchar(128) NULL CHECK (traceparent IS NULL OR traceparent ~ '^00-[0-9a-f]{32}-[0-9a-f]{16}-[0-9a-f]{2}$'),
    causation_id uuid NULL,
    correlation_id uuid NULL,
    headers_json jsonb NOT NULL DEFAULT '{}'::jsonb,
    tx_id xid8 NOT NULL DEFAULT pg_catalog.pg_current_xact_id(),
    created_at timestamptz(6) NOT NULL DEFAULT pg_catalog.clock_timestamp(),
    published_at timestamptz(6) NULL,
    PRIMARY KEY (created_at, event_id),
    UNIQUE (created_at, stream_key, stream_seq),
    CHECK (
        actor_type <> 'anonymous'
        OR (actor_id IS NULL AND active_role_id IS NULL AND traceparent IS NULL AND causation_id IS NULL AND correlation_id IS NULL)
    ),
    CHECK (
        actor_type <> 'system'
        OR (actor_id IS NULL AND active_role_id IS NULL)
    ),
    CHECK (
        actor_type NOT IN ('human', 'ai_agent')
        OR (
            actor_id IS NOT NULL
            AND traceparent IS NOT NULL
            AND (routing_scope <> 'intra_account' OR active_role_id IS NOT NULL)
        )
    )
) PARTITION BY RANGE (created_at);

CREATE INDEX IF NOT EXISTS idx_integration_events_unpublished
    ON {$qSchema}.events (created_at ASC, tx_id ASC)
    WHERE published_at IS NULL;

CREATE TABLE IF NOT EXISTS {$qSchema}.deliveries (
    id uuid NOT NULL DEFAULT uuidv7(),
    event_id uuid NOT NULL,
    event_created_at timestamptz(6) NOT NULL,
    consumer_name text NOT NULL CHECK (pg_catalog.btrim(consumer_name) <> ''),
    stream_key varchar(191) NOT NULL CHECK (pg_catalog.char_length(stream_key) BETWEEN 1 AND 191),
    stream_seq bigint NOT NULL CHECK (stream_seq >= 1),
    state text NOT NULL DEFAULT 'pending' CHECK (state IN ('pending', 'leased', 'acked', 'dead_letter')),
    attempts integer NOT NULL DEFAULT 0 CHECK (attempts >= 0),
    out_of_order_deferrals integer NOT NULL DEFAULT 0 CHECK (out_of_order_deferrals >= 0),
    lease_token uuid NULL,
    lease_expires_at timestamptz(6) NULL,
    lease_holder text NULL,
    available_at timestamptz(6) NOT NULL DEFAULT pg_catalog.clock_timestamp(),
    acked_at timestamptz(6) NULL,
    dead_lettered_at timestamptz(6) NULL,
    last_error_code text NULL,
    last_error_detail text NULL,
    dlq_reason text NULL,
    created_at timestamptz(6) NOT NULL DEFAULT pg_catalog.clock_timestamp(),
    updated_at timestamptz(6) NOT NULL DEFAULT pg_catalog.clock_timestamp(),
    PRIMARY KEY (created_at, id),
    UNIQUE (created_at, consumer_name, event_id)
) PARTITION BY RANGE (created_at);

ALTER TABLE {$qSchema}.deliveries
    ADD COLUMN IF NOT EXISTS worker_lease_key text,
    ADD COLUMN IF NOT EXISTS worker_fencing_token bigint;

CREATE INDEX IF NOT EXISTS idx_integration_deliveries_pending
    ON {$qSchema}.deliveries (consumer_name, available_at ASC, stream_seq ASC)
    WHERE state = 'pending';

CREATE INDEX IF NOT EXISTS idx_integration_deliveries_leased
    ON {$qSchema}.deliveries (consumer_name, lease_expires_at ASC)
    WHERE state = 'leased';

CREATE INDEX IF NOT EXISTS idx_integration_deliveries_stream_active
    ON {$qSchema}.deliveries (consumer_name, stream_key, stream_seq ASC)
    WHERE state IN ('pending', 'leased');

CREATE TABLE IF NOT EXISTS {$qSchema}.consumer_stream_cursors (
    consumer_name text NOT NULL,
    stream_key varchar(191) NOT NULL,
    last_acked_seq bigint NOT NULL DEFAULT 0 CHECK (last_acked_seq >= 0),
    updated_at timestamptz(6) NOT NULL DEFAULT pg_catalog.clock_timestamp(),
    PRIMARY KEY (consumer_name, stream_key)
);

CREATE TABLE IF NOT EXISTS {$qSchema}.worker_leases (
    lease_key text PRIMARY KEY,
    holder_id text NOT NULL CHECK (pg_catalog.btrim(holder_id) <> ''),
    fencing_token bigint NOT NULL DEFAULT 1 CHECK (fencing_token >= 1),
    lease_version bigint GENERATED ALWAYS AS (fencing_token) STORED,
    lease_token uuid NOT NULL DEFAULT uuidv7(),
    expires_at timestamptz(6) NOT NULL,
    acquired_at timestamptz(6) NOT NULL DEFAULT pg_catalog.clock_timestamp(),
    renewed_at timestamptz(6) NOT NULL DEFAULT pg_catalog.clock_timestamp()
);

CREATE INDEX IF NOT EXISTS idx_integration_worker_leases_expires_at
    ON {$qSchema}.worker_leases (expires_at ASC);

CREATE TABLE IF NOT EXISTS {$qSchema}.carrier_outbox (
    event_id uuid PRIMARY KEY DEFAULT uuidv7(),
    tx_id xid8 NOT NULL DEFAULT pg_catalog.pg_current_xact_id(),
    producer_cell text NOT NULL CHECK (producer_cell ~ '^[a-z][a-z0-9-]{1,62}$'),
    routing_scope text NOT NULL CHECK (routing_scope IN ('intra_account', 'cross_plane')),
    event_type text NOT NULL CHECK (event_type ~ '^[a-z][a-z0-9_]*\.[a-z][a-z0-9_.]*$'),
    schema_version integer NOT NULL DEFAULT 1 CHECK (schema_version >= 1),
    occurred_at timestamptz(6) NOT NULL DEFAULT pg_catalog.clock_timestamp(),
    account_id uuid NOT NULL,
    company_id uuid NULL,
    origin_scope_type text NOT NULL CHECK (origin_scope_type IN ('control_plane', 'account', 'company', 'department', 'entity', 'vertical')),
    origin_scope_id varchar(128) NOT NULL,
    actor_type text NOT NULL CHECK (actor_type IN ('human', 'system', 'ai_agent', 'anonymous')),
    actor_id uuid NULL,
    active_role_id uuid NULL,
    stream_key varchar(191) NOT NULL,
    stream_seq bigint NOT NULL CHECK (stream_seq >= 1),
    revision bigint NOT NULL DEFAULT 0 CHECK (revision >= 0),
    headers_json jsonb NOT NULL DEFAULT '{}'::jsonb,
    payload_jcs jsonb NOT NULL,
    payload_digest varchar(96) NOT NULL CHECK (payload_digest ~ '^jcs-sha256-v1:[0-9a-f]{64}$'),
    traceparent varchar(128) NULL,
    causation_id uuid NULL,
    correlation_id uuid NULL,
    created_at timestamptz(6) NOT NULL DEFAULT pg_catalog.clock_timestamp(),
    published_at timestamptz(6) NULL
) WITH (fillfactor = 75);

CREATE INDEX IF NOT EXISTS idx_integration_carrier_outbox_pending
    ON {$qSchema}.carrier_outbox (tx_id ASC, created_at ASC)
    WHERE published_at IS NULL;

CREATE TABLE IF NOT EXISTS {$qSchema}.carrier_inbox (
    consumer_name text NOT NULL,
    event_id uuid NOT NULL,
    stream_key varchar(191) NULL,
    stream_seq bigint NULL,
    processed_at timestamptz(6) NOT NULL DEFAULT pg_catalog.clock_timestamp(),
    PRIMARY KEY (consumer_name, event_id)
);

CREATE TABLE IF NOT EXISTS {$qSchema}.carrier_intents (
    id uuid PRIMARY KEY DEFAULT uuidv7(),
    account_id uuid NOT NULL,
    scope_id uuid NULL,
    intent_kind text NOT NULL CHECK (pg_catalog.btrim(intent_kind) <> ''),
    idempotency_key varchar(128) NOT NULL,
    operation_id uuid NOT NULL UNIQUE,
    input_digest varchar(96) NOT NULL CHECK (input_digest ~ '^jcs-sha256-v1:[0-9a-f]{64}$'),
    payload_jcs jsonb NOT NULL,
    state text NOT NULL DEFAULT 'pending' CHECK (state IN ('pending', 'submitting', 'completed', 'published', 'uncertain', 'superseded', 'expired_stale', 'dead_letter', 'failed')),
    attempts integer NOT NULL DEFAULT 0 CHECK (attempts >= 0),
    fencing_token bigint NOT NULL DEFAULT 0 CHECK (fencing_token >= 0),
    lease_token uuid NULL,
    lease_expires_at timestamptz(6) NULL,
    available_at timestamptz(6) NOT NULL DEFAULT pg_catalog.clock_timestamp(),
    expires_at timestamptz(6) NULL,
    remote_replayed boolean NULL,
    remote_receipt_json jsonb NULL,
    last_error_code text NULL,
    last_error_redacted text NULL,
    created_at timestamptz(6) NOT NULL DEFAULT pg_catalog.clock_timestamp(),
    updated_at timestamptz(6) NOT NULL DEFAULT pg_catalog.clock_timestamp(),
    UNIQUE (account_id, idempotency_key)
) WITH (fillfactor = 70);

CREATE INDEX IF NOT EXISTS idx_integration_carrier_intents_pending
    ON {$qSchema}.carrier_intents (available_at ASC)
    WHERE state = 'pending';

CREATE INDEX IF NOT EXISTS idx_integration_carrier_intents_submitting
    ON {$qSchema}.carrier_intents (lease_expires_at ASC)
    WHERE state = 'submitting';

CREATE INDEX IF NOT EXISTS idx_integration_carrier_intents_uncertain
    ON {$qSchema}.carrier_intents (updated_at ASC)
    WHERE state = 'uncertain';

CREATE TABLE IF NOT EXISTS {$qSchema}.carrier_audit (
    id uuid PRIMARY KEY DEFAULT uuidv7(),
    action text NOT NULL CHECK (pg_catalog.btrim(action) <> ''),
    operator_id uuid NULL,
    target_ids uuid[] NOT NULL DEFAULT '{}'::uuid[],
    reason text NOT NULL,
    metadata_json jsonb NOT NULL DEFAULT '{}'::jsonb,
    created_at timestamptz(6) NOT NULL DEFAULT pg_catalog.clock_timestamp()
);

CREATE TABLE IF NOT EXISTS {$qSchema}.effects (
    id uuid PRIMARY KEY DEFAULT uuidv7(),
    account_id uuid NOT NULL,
    scope_id uuid NULL,
    effect_kind text NOT NULL CHECK (pg_catalog.btrim(effect_kind) <> ''),
    idempotency_key varchar(128) NOT NULL,
    operation_id uuid NOT NULL UNIQUE,
    input_digest varchar(96) NOT NULL CHECK (input_digest ~ '^jcs-sha256-v1:[0-9a-f]{64}$'),
    status text NOT NULL DEFAULT 'pending_local' CHECK (status IN ('pending_local', 'submitting', 'mark_recorded', 'archive_pending', 'archive_completed', 'archive_failed', 'uncertain', 'completed', 'failed')),
    remote_replayed boolean NOT NULL DEFAULT false,
    remote_status smallint NULL,
    result_json jsonb NULL,
    error_code text NULL,
    created_at timestamptz(6) NOT NULL DEFAULT pg_catalog.clock_timestamp(),
    updated_at timestamptz(6) NOT NULL DEFAULT pg_catalog.clock_timestamp(),
    completed_at timestamptz(6) NULL,
    UNIQUE (account_id, effect_kind, idempotency_key)
) WITH (fillfactor = 75);

{$partitionSql}
{$routinesSql}
{$ownershipAndGrantsSql}
SQL;
        }

        /**
         * Ensures daily range partitions exist for [anchor - daysBefore .. anchor + daysAhead] UTC.
         *
         * @return list<string> Created or verified partition relation names
         */
        public function ensureDailyPartitions(
            ConnectionInterface $db,
            DateTimeImmutable $anchorUtc,
            int $daysBefore = 1,
            int $daysAhead = 7,
            string $schema = 'integration',
            ?string $ownerRole = null,
        ): array {
            self::assertIdentifier($schema, 'schema');
            if ($ownerRole !== null) {
                self::assertIdentifier($ownerRole, 'ownerRole');
            }

            $utc = $anchorUtc->setTimezone(new DateTimeZone('UTC'))->setTime(0, 0, 0);
            $sql = $this->buildDailyPartitionsSql($schema, $utc, $daysBefore, $daysAhead, $ownerRole);
            if ($sql !== '') {
                $db->unprepared($sql);
            }

            $names = [];
            for ($offset = -$daysBefore; $offset <= $daysAhead; $offset++) {
                $day = $utc->modify(sprintf('%+d days', $offset));
                $suffix = $day->format('Y_m_d');
                $names[] = "events_p{$suffix}";
                $names[] = "deliveries_p{$suffix}";
            }

            return $names;
        }

        /**
         * Detaches a daily partition non-blockingly outside any database transaction.
         */
        public function detachPartitionConcurrently(
            ConnectionInterface $db,
            string $parentTable,
            string $partitionName,
            string $schema = 'integration',
            bool $dropAfterDetach = false,
        ): void {
            if ($db->transactionLevel() !== 0) {
                throw new LogicException('DETACH PARTITION CONCURRENTLY must execute outside any database transaction.');
            }
            $pdo = method_exists($db, 'getRawPdo') ? $db->getRawPdo() : (method_exists($db, 'getPdo') ? $db->getPdo() : null);
            if ($pdo instanceof \PDO && $pdo->inTransaction()) {
                throw new LogicException('DETACH PARTITION CONCURRENTLY cannot execute while PDO is in a transaction.');
            }

            self::assertIdentifier($schema, 'schema');
            self::assertIdentifier($parentTable, 'parentTable');
            self::assertIdentifier($partitionName, 'partitionName');

            $qSchema = self::quoteIdent($schema);
            $qParent = self::quoteIdent($parentTable);
            $qPart = self::quoteIdent($partitionName);

            $db->unprepared("SET lock_timeout = '2s'; SET statement_timeout = '60s';");
            $db->unprepared("ALTER TABLE {$qSchema}.{$qParent} DETACH PARTITION {$qSchema}.{$qPart} CONCURRENTLY;");

            if ($dropAfterDetach) {
                $stillAttached = $db->selectOne(
                    'SELECT 1 AS attached FROM pg_catalog.pg_inherits i
                       JOIN pg_catalog.pg_class c ON c.oid = i.inhrelid
                       JOIN pg_catalog.pg_namespace n ON n.oid = c.relnamespace
                      WHERE n.nspname = ? AND c.relname = ?',
                    [$schema, $partitionName],
                    false,
                );
                if ($stillAttached !== null) {
                    throw new LogicException(sprintf('Refusing to drop partition %s.%s because it is still attached.', $schema, $partitionName));
                }

                $db->unprepared("DROP TABLE IF EXISTS {$qSchema}.{$qPart};");
            }
        }

        /**
         * Detaches all daily partitions strictly older than $cutoffDateUtc (non-transactional).
         *
         * @return list<string>
         */
        public function detachExpiredPartitionsConcurrently(
            ConnectionInterface $db,
            DateTimeImmutable $cutoffDateUtc,
            string $schema = 'integration',
            bool $dropAfterDetach = false,
        ): array {
            if ($db->transactionLevel() !== 0) {
                throw new LogicException('detachExpiredPartitionsConcurrently() must run outside any database transaction.');
            }

            self::assertIdentifier($schema, 'schema');
            $cutoffStr = $cutoffDateUtc->setTimezone(new DateTimeZone('UTC'))->format('Y_m_d');

            $rows = $db->select(
                "SELECT p.relname AS parent_name, c.relname AS part_name
                   FROM pg_catalog.pg_inherits i
                   JOIN pg_catalog.pg_class p ON p.oid = i.inhparent
                   JOIN pg_catalog.pg_class c ON c.oid = i.inhrelid
                   JOIN pg_catalog.pg_namespace n ON n.oid = c.relnamespace
                  WHERE n.nspname = ?
                    AND p.relname IN ('events', 'deliveries')
                    AND c.relname ~ '^(events|deliveries)_p[0-9]{4}_[0-9]{2}_[0-9]{2}$'
                  ORDER BY c.relname ASC",
                [$schema],
                false,
            );

            $detached = [];
            foreach ($rows as $row) {
                $parent = is_array($row) ? (string) ($row['parent_name'] ?? '') : (string) ($row->parent_name ?? '');
                $part = is_array($row) ? (string) ($row['part_name'] ?? '') : (string) ($row->part_name ?? '');
                if ($parent === '' || $part === '') {
                    continue;
                }
                $datePart = substr($part, -10);
                if ($datePart < $cutoffStr) {
                    $this->detachPartitionConcurrently($db, $parent, $part, $schema, $dropAfterDetach);
                    $detached[] = $part;
                }
            }

            return $detached;
        }

        /**
         * Creates a non-transactional Laravel Migration helper (`$withinTransaction = false`)
         * for concurrent partition detach maintenance.
         */
        public function createMaintenanceMigration(
            DateTimeImmutable $cutoffDateUtc,
            string $schema = 'integration',
            bool $dropAfterDetach = false,
            ?ConnectionInterface $db = null,
            ?string $connectionName = null,
        ): IntegrationPartitionMaintenanceMigration {
            return new IntegrationPartitionMaintenanceMigration(
                installer: $this,
                cutoffDateUtc: $cutoffDateUtc,
                schema: $schema,
                dropAfterDetach: $dropAfterDetach,
                db: $db,
                connectionName: $connectionName,
            );
        }

        private function buildDailyPartitionsSql(
            string $schema,
            DateTimeImmutable $anchorUtc,
            int $daysBefore,
            int $daysAhead,
            ?string $ownerRole,
        ): string {
            if ($daysBefore < 0 || $daysAhead < 0 || ($daysBefore + $daysAhead) > 90) {
                throw new InvalidArgumentException('Daily partition pre-creation range is out of bounds.');
            }

            $qSchema = self::quoteIdent($schema);
            $chunks = [];
            for ($offset = -$daysBefore; $offset <= $daysAhead; $offset++) {
                $start = $anchorUtc->modify(sprintf('%+d days', $offset));
                $end = $start->modify('+1 day');
                $suffix = $start->format('Y_m_d');
                $fromLit = $start->format('Y-m-d 00:00:00+00');
                $toLit = $end->format('Y-m-d 00:00:00+00');

                foreach (['events', 'deliveries'] as $parent) {
                    $part = "{$parent}_p{$suffix}";
                    $qParent = self::quoteIdent($parent);
                    $qPart = self::quoteIdent($part);
                    $chunks[] = <<<SQL
CREATE TABLE IF NOT EXISTS {$qSchema}.{$qPart}
    PARTITION OF {$qSchema}.{$qParent}
    FOR VALUES FROM ('{$fromLit}') TO ('{$toLit}')
    WITH (
        fillfactor = 70,
        autovacuum_vacuum_scale_factor = 0.02,
        autovacuum_vacuum_threshold = 200,
        autovacuum_vacuum_cost_limit = 2000,
        autovacuum_vacuum_cost_delay = 2,
        autovacuum_parallel_workers = 2
    );
SQL;
                    if ($ownerRole !== null) {
                        $qOwner = self::quoteIdent($ownerRole);
                        $chunks[] = "ALTER TABLE {$qSchema}.{$qPart} OWNER TO {$qOwner};";
                    }
                }
            }

            return implode("\n", $chunks)."\n";
        }

        /**
         * @param  array<string, string>  $map
         */
        private function buildSessionUserCaseSql(array $map): string
        {
            $lines = [];
            foreach ($map as $role => $cell) {
                $lines[] = sprintf("        WHEN '%s' THEN '%s'", $role, $cell);
            }

            return implode("\n", $lines);
        }

        private function buildRoutinesSql(string $qSchema, string $caseBranches): string
        {
            $maxAttempts = self::MAX_ATTEMPTS;

            // Lock both rows before testing expiration so a wait on a row lock cannot extend the lease.
            $lockSettlementSql = <<<SQL
WITH settlement_lease AS MATERIALIZED (
        SELECT d.created_at, d.id, d.lease_expires_at, wl.expires_at AS worker_expires_at
          FROM {$qSchema}.deliveries d
          JOIN {$qSchema}.worker_leases wl
            ON wl.lease_key = d.worker_lease_key
           AND wl.fencing_token = d.worker_fencing_token
           AND wl.holder_id = d.lease_holder
         WHERE d.created_at = p_created_at
           AND d.id = p_delivery_id
           AND d.state = 'leased'
           AND d.lease_token = p_lease_token
           AND d.worker_lease_key = p_lease_key
           AND d.worker_fencing_token = p_fencing_token
           FOR UPDATE OF d FOR SHARE OF wl
    )
SQL;

            return <<<SQL
CREATE OR REPLACE FUNCTION {$qSchema}.publish_event_v1(
    p_event_id uuid,
    p_producer_cell text,
    p_routing_scope text,
    p_event_type text,
    p_stream_key text,
    p_stream_seq bigint,
    p_account_id uuid,
    p_company_id uuid,
    p_origin_scope_type text,
    p_origin_scope_id text,
    p_actor_type text,
    p_actor_id uuid,
    p_active_role_id uuid,
    p_revision bigint,
    p_payload_jcs jsonb,
    p_payload_digest varchar(96),
    p_traceparent varchar(128) DEFAULT NULL,
    p_causation_id uuid DEFAULT NULL,
    p_correlation_id uuid DEFAULT NULL,
    p_occurred_at timestamptz(6) DEFAULT NULL,
    p_headers_json jsonb DEFAULT '{}'::jsonb,
    p_consumers text[] DEFAULT NULL,
    p_schema_version integer DEFAULT 1
) RETURNS timestamptz(6)
LANGUAGE plpgsql
SECURITY DEFINER
SET search_path = pg_catalog, {$qSchema}, pg_temp
AS \$\$
DECLARE
    v_allowed_cell text;
    v_created_at timestamptz(6);
    v_consumer text;
BEGIN
    v_allowed_cell := CASE session_user
{$caseBranches}
        ELSE NULL
    END;

    IF v_allowed_cell IS NULL OR p_producer_cell IS DISTINCT FROM v_allowed_cell THEN
        RAISE EXCEPTION 'Unauthorized producer_cell "%" for session_user "%"',
            COALESCE(p_producer_cell, '<null>'), session_user
            USING ERRCODE = '42501';
    END IF;

    v_created_at := pg_catalog.clock_timestamp();

    INSERT INTO {$qSchema}.events (
        event_id, event_type, schema_version, occurred_at, producer_cell, routing_scope,
        account_id, company_id, origin_scope_type, origin_scope_id,
        actor_type, actor_id, active_role_id, stream_key, stream_seq, revision,
        payload_jcs, payload_digest, traceparent, causation_id, correlation_id,
        headers_json, created_at
    ) VALUES (
        p_event_id, p_event_type, GREATEST(1, COALESCE(p_schema_version, 1)), COALESCE(p_occurred_at, v_created_at), v_allowed_cell, p_routing_scope,
        p_account_id, p_company_id, p_origin_scope_type, p_origin_scope_id,
        p_actor_type, p_actor_id, p_active_role_id, p_stream_key, p_stream_seq, p_revision,
        p_payload_jcs, p_payload_digest, p_traceparent, p_causation_id, p_correlation_id,
        COALESCE(p_headers_json, '{}'::jsonb), v_created_at
    );

    IF p_consumers IS NOT NULL AND pg_catalog.cardinality(p_consumers) > 0 THEN
        FOR v_consumer IN
            SELECT DISTINCT pg_catalog.btrim(c)
              FROM pg_catalog.unnest(p_consumers) AS c
             WHERE pg_catalog.btrim(COALESCE(c, '')) <> ''
        LOOP
            INSERT INTO {$qSchema}.deliveries (
                event_id, event_created_at, consumer_name, stream_key, stream_seq,
                state, available_at, created_at, updated_at
            ) VALUES (
                p_event_id, v_created_at, v_consumer, p_stream_key, p_stream_seq,
                'pending', v_created_at, v_created_at, v_created_at
            )
            ON CONFLICT (created_at, consumer_name, event_id) DO NOTHING;
        END LOOP;
    END IF;

    RETURN v_created_at;
END;
\$\$;

CREATE OR REPLACE FUNCTION {$qSchema}.enqueue_outbox_v1(
    p_event_id uuid,
    p_producer_cell text,
    p_routing_scope text,
    p_event_type text,
    p_stream_key text,
    p_stream_seq bigint,
    p_account_id uuid,
    p_company_id uuid,
    p_origin_scope_type text,
    p_origin_scope_id text,
    p_actor_type text,
    p_actor_id uuid,
    p_active_role_id uuid,
    p_revision bigint,
    p_payload_jcs jsonb,
    p_payload_digest varchar(96),
    p_traceparent varchar(128) DEFAULT NULL,
    p_causation_id uuid DEFAULT NULL,
    p_correlation_id uuid DEFAULT NULL,
    p_occurred_at timestamptz(6) DEFAULT NULL,
    p_headers_json jsonb DEFAULT '{}'::jsonb,
    p_schema_version integer DEFAULT 1
) RETURNS uuid
LANGUAGE plpgsql
SECURITY DEFINER
SET search_path = pg_catalog, {$qSchema}, pg_temp
AS \$\$
DECLARE
    v_allowed_cell text;
    v_now timestamptz(6);
BEGIN
    v_allowed_cell := CASE session_user
{$caseBranches}
        ELSE NULL
    END;

    IF v_allowed_cell IS NULL OR p_producer_cell IS DISTINCT FROM v_allowed_cell THEN
        RAISE EXCEPTION 'Unauthorized producer_cell "%" for session_user "%"',
            COALESCE(p_producer_cell, '<null>'), session_user
            USING ERRCODE = '42501';
    END IF;

    v_now := pg_catalog.clock_timestamp();

    INSERT INTO {$qSchema}.carrier_outbox (
        event_id, producer_cell, routing_scope, event_type, schema_version, occurred_at,
        account_id, company_id, origin_scope_type, origin_scope_id,
        actor_type, actor_id, active_role_id, stream_key, stream_seq, revision,
        headers_json, payload_jcs, payload_digest, traceparent, causation_id, correlation_id,
        created_at
    ) VALUES (
        p_event_id, v_allowed_cell, p_routing_scope, p_event_type, GREATEST(1, COALESCE(p_schema_version, 1)), COALESCE(p_occurred_at, v_now),
        p_account_id, p_company_id, p_origin_scope_type, p_origin_scope_id,
        p_actor_type, p_actor_id, p_active_role_id, p_stream_key, p_stream_seq, p_revision,
        COALESCE(p_headers_json, '{}'::jsonb), p_payload_jcs, p_payload_digest,
        p_traceparent, p_causation_id, p_correlation_id, v_now
    );

    RETURN p_event_id;
END;
\$\$;

CREATE OR REPLACE FUNCTION {$qSchema}.appendevt(
    p_event_id uuid,
    p_consumers text[] DEFAULT NULL
) RETURNS timestamptz(6)
LANGUAGE plpgsql
SECURITY DEFINER
SET search_path = pg_catalog, {$qSchema}, pg_temp
AS \$\$
DECLARE
    v_row {$qSchema}.carrier_outbox%ROWTYPE;
    v_created_at timestamptz(6);
    v_consumer text;
BEGIN
    SELECT * INTO v_row
      FROM {$qSchema}.carrier_outbox co
     WHERE co.event_id = p_event_id
       AND co.published_at IS NULL
       AND co.tx_id < pg_catalog.pg_snapshot_xmin(pg_catalog.pg_current_snapshot())
     FOR UPDATE;

    IF NOT FOUND THEN
        RETURN NULL;
    END IF;

    v_created_at := pg_catalog.clock_timestamp();

    INSERT INTO {$qSchema}.events (
        event_id, event_type, schema_version, occurred_at, producer_cell, routing_scope,
        account_id, company_id, origin_scope_type, origin_scope_id,
        actor_type, actor_id, active_role_id, stream_key, stream_seq, revision,
        payload_jcs, payload_digest, traceparent, causation_id, correlation_id,
        headers_json, created_at
    ) VALUES (
        v_row.event_id, v_row.event_type, v_row.schema_version, v_row.occurred_at, v_row.producer_cell, v_row.routing_scope,
        v_row.account_id, v_row.company_id, v_row.origin_scope_type, v_row.origin_scope_id,
        v_row.actor_type, v_row.actor_id, v_row.active_role_id, v_row.stream_key, v_row.stream_seq, v_row.revision,
        v_row.payload_jcs, v_row.payload_digest, v_row.traceparent, v_row.causation_id, v_row.correlation_id,
        v_row.headers_json, v_created_at
    );

    IF p_consumers IS NOT NULL AND pg_catalog.cardinality(p_consumers) > 0 THEN
        FOR v_consumer IN
            SELECT DISTINCT pg_catalog.btrim(c)
              FROM pg_catalog.unnest(p_consumers) AS c
             WHERE pg_catalog.btrim(COALESCE(c, '')) <> ''
        LOOP
            INSERT INTO {$qSchema}.deliveries (
                event_id, event_created_at, consumer_name, stream_key, stream_seq,
                state, available_at, created_at, updated_at
            ) VALUES (
                v_row.event_id, v_created_at, v_consumer, v_row.stream_key, v_row.stream_seq,
                'pending', v_created_at, v_created_at, v_created_at
            )
            ON CONFLICT (created_at, consumer_name, event_id) DO NOTHING;
        END LOOP;
    END IF;

    UPDATE {$qSchema}.carrier_outbox
       SET published_at = v_created_at
     WHERE event_id = v_row.event_id;

    RETURN v_created_at;
END;
\$\$;

CREATE OR REPLACE FUNCTION {$qSchema}.enqueue_deliveries_v1(
    p_event_created_at timestamptz(6),
    p_event_id uuid,
    p_consumers text[]
) RETURNS integer
LANGUAGE plpgsql
SECURITY DEFINER
SET search_path = pg_catalog, {$qSchema}, pg_temp
AS \$\$
DECLARE
    v_ev {$qSchema}.events%ROWTYPE;
    v_consumer text;
    v_inserted integer := 0;
    v_now timestamptz(6);
BEGIN
    SELECT * INTO v_ev
      FROM {$qSchema}.events e
     WHERE e.created_at = p_event_created_at
       AND e.event_id = p_event_id;

    IF NOT FOUND OR p_consumers IS NULL OR pg_catalog.cardinality(p_consumers) = 0 THEN
        RETURN 0;
    END IF;

    v_now := pg_catalog.clock_timestamp();

    FOR v_consumer IN
        SELECT DISTINCT pg_catalog.btrim(c)
          FROM pg_catalog.unnest(p_consumers) AS c
         WHERE pg_catalog.btrim(COALESCE(c, '')) <> ''
    LOOP
        INSERT INTO {$qSchema}.deliveries (
            event_id, event_created_at, consumer_name, stream_key, stream_seq,
            state, available_at, created_at, updated_at
        ) VALUES (
            v_ev.event_id, v_ev.created_at, v_consumer, v_ev.stream_key, v_ev.stream_seq,
            'pending', v_now, v_ev.created_at, v_now
        )
        ON CONFLICT (created_at, consumer_name, event_id) DO NOTHING;
        IF FOUND THEN
            v_inserted := v_inserted + 1;
        END IF;
    END LOOP;

    RETURN v_inserted;
END;
\$\$;

CREATE OR REPLACE FUNCTION {$qSchema}.acquire_worker_lease_v1(
    p_lease_key text,
    p_holder_id text,
    p_ttl_seconds integer DEFAULT 30
) RETURNS TABLE (
    lease_key text,
    holder_id text,
    fencing_token bigint,
    lease_version bigint,
    lease_token uuid,
    expires_at timestamptz(6)
)
LANGUAGE plpgsql
SECURITY DEFINER
SET search_path = pg_catalog, {$qSchema}, pg_temp
AS \$\$
#variable_conflict use_column
DECLARE
    v_now timestamptz(6);
    v_expires timestamptz(6);
BEGIN
    v_now := pg_catalog.clock_timestamp();
    v_expires := v_now + pg_catalog.make_interval(secs => GREATEST(1, COALESCE(p_ttl_seconds, 30)));

    RETURN QUERY
    INSERT INTO {$qSchema}.worker_leases AS wl (
        lease_key, holder_id, fencing_token, lease_token, expires_at, acquired_at, renewed_at
    ) VALUES (
        p_lease_key, p_holder_id, 1, uuidv7(), v_expires, v_now, v_now
    )
    ON CONFLICT (lease_key) DO UPDATE
       SET holder_id = EXCLUDED.holder_id,
           fencing_token = wl.fencing_token + 1,
           lease_token = EXCLUDED.lease_token,
           expires_at = EXCLUDED.expires_at,
           renewed_at = v_now
     WHERE wl.expires_at <= v_now
        OR wl.holder_id = EXCLUDED.holder_id
    RETURNING wl.lease_key, wl.holder_id, wl.fencing_token, wl.lease_version, wl.lease_token, wl.expires_at;
END;
\$\$;

CREATE OR REPLACE FUNCTION {$qSchema}.renew_worker_lease_v1(
    p_lease_key text,
    p_holder_id text,
    p_fencing_token bigint,
    p_ttl_seconds integer DEFAULT 30
) RETURNS TABLE (
    lease_key text,
    holder_id text,
    fencing_token bigint,
    lease_version bigint,
    lease_token uuid,
    expires_at timestamptz(6)
)
LANGUAGE plpgsql
SECURITY DEFINER
SET search_path = pg_catalog, {$qSchema}, pg_temp
AS \$\$
DECLARE
    v_now timestamptz(6);
    v_expires timestamptz(6);
BEGIN
    v_now := pg_catalog.clock_timestamp();
    v_expires := v_now + pg_catalog.make_interval(secs => GREATEST(1, COALESCE(p_ttl_seconds, 30)));

    RETURN QUERY
    UPDATE {$qSchema}.worker_leases AS wl
       SET expires_at = v_expires,
           renewed_at = v_now
     WHERE wl.lease_key = p_lease_key
       AND wl.holder_id = p_holder_id
       AND wl.fencing_token = p_fencing_token
       AND wl.expires_at > v_now
    RETURNING wl.lease_key, wl.holder_id, wl.fencing_token, wl.lease_version, wl.lease_token, wl.expires_at;
END;
\$\$;

CREATE OR REPLACE FUNCTION {$qSchema}.release_worker_lease_v1(
    p_lease_key text,
    p_holder_id text,
    p_fencing_token bigint
) RETURNS boolean
LANGUAGE plpgsql
SECURITY DEFINER
SET search_path = pg_catalog, {$qSchema}, pg_temp
AS \$\$
DECLARE
    v_now timestamptz(6);
BEGIN
    v_now := pg_catalog.clock_timestamp();
    UPDATE {$qSchema}.worker_leases wl
       SET expires_at = v_now,
           renewed_at = v_now
     WHERE wl.lease_key = p_lease_key
       AND wl.holder_id = p_holder_id
       AND wl.fencing_token = p_fencing_token
       AND wl.expires_at > v_now;

    RETURN FOUND;
END;
\$\$;

CREATE OR REPLACE FUNCTION {$qSchema}.verify_worker_lease_v1(
    p_lease_key text,
    p_fencing_token bigint
) RETURNS boolean
LANGUAGE sql
SECURITY DEFINER
SET search_path = pg_catalog, {$qSchema}, pg_temp
AS \$\$
    SELECT EXISTS (
        SELECT 1
          FROM {$qSchema}.worker_leases wl
         WHERE wl.lease_key = p_lease_key
           AND wl.fencing_token = p_fencing_token
           AND wl.expires_at > pg_catalog.clock_timestamp()
    );
\$\$;

CREATE OR REPLACE FUNCTION {$qSchema}.claim_deliveries_v1(
    p_consumer_name text,
    p_worker_id text,
    p_lease_ttl_seconds integer DEFAULT 30,
    p_limit integer DEFAULT 50,
    p_lease_key text DEFAULT NULL,
    p_fencing_token bigint DEFAULT NULL
) RETURNS TABLE (
    delivery_id uuid,
    delivery_created_at timestamptz(6),
    event_id uuid,
    event_created_at timestamptz(6),
    event_type text,
    schema_version integer,
    occurred_at timestamptz(6),
    producer_cell text,
    routing_scope text,
    account_id uuid,
    company_id uuid,
    origin_scope_type text,
    origin_scope_id varchar(128),
    actor_type text,
    actor_id uuid,
    active_role_id uuid,
    stream_key varchar(191),
    stream_seq bigint,
    revision bigint,
    payload_jcs jsonb,
    payload_digest varchar(96),
    traceparent varchar(128),
    causation_id uuid,
    correlation_id uuid,
    attempts integer,
    out_of_order_deferrals integer,
    lease_token uuid,
    lease_expires_at timestamptz(6),
    last_acked_seq bigint,
    min_other_active_seq bigint
)
LANGUAGE plpgsql
SECURITY DEFINER
SET search_path = pg_catalog, {$qSchema}, pg_temp
AS \$\$
DECLARE
    v_now timestamptz(6);
    v_expires timestamptz(6);
    v_safe_limit integer;
BEGIN
    PERFORM 1
       FROM {$qSchema}.worker_leases wl
      WHERE wl.lease_key = p_lease_key
        AND wl.holder_id = p_worker_id
        AND wl.fencing_token = p_fencing_token
        AND wl.expires_at > pg_catalog.clock_timestamp()
        FOR SHARE;
    IF NOT FOUND THEN
        RAISE EXCEPTION 'worker_lease_fence_lost' USING ERRCODE = 'P0001';
    END IF;

    v_now := pg_catalog.clock_timestamp();
    v_expires := v_now + pg_catalog.make_interval(secs => GREATEST(1, COALESCE(p_lease_ttl_seconds, 30)));
    v_safe_limit := LEAST(GREATEST(COALESCE(p_limit, 50), 1), 200);

    UPDATE {$qSchema}.deliveries d
       SET state = 'dead_letter',
           dead_lettered_at = v_now,
           dlq_reason = 'max_attempts_exceeded',
           lease_token = NULL,
           lease_expires_at = NULL,
           lease_holder = NULL,
           worker_lease_key = NULL,
           worker_fencing_token = NULL,
           updated_at = v_now
     WHERE d.consumer_name = p_consumer_name
       AND d.state = 'leased'
       AND d.lease_expires_at <= v_now
       AND d.attempts >= {$maxAttempts};

    RETURN QUERY
    WITH candidates AS (
        SELECT d.created_at, d.id
          FROM {$qSchema}.deliveries d
         WHERE d.consumer_name = p_consumer_name
           AND d.attempts < {$maxAttempts}
           AND (
               (d.state = 'pending' AND d.available_at <= v_now)
               OR (d.state = 'leased' AND d.lease_expires_at <= v_now)
           )
           AND NOT EXISTS (
               SELECT 1
                 FROM {$qSchema}.deliveries active_l
                WHERE active_l.consumer_name = d.consumer_name
                  AND active_l.stream_key = d.stream_key
                  AND active_l.state = 'leased'
                  AND active_l.lease_expires_at > v_now
                  AND active_l.lease_holder IS DISTINCT FROM p_worker_id
           )
         ORDER BY d.stream_key ASC, d.stream_seq ASC, d.created_at ASC
         LIMIT v_safe_limit
           FOR UPDATE OF d SKIP LOCKED
    ),
    leased AS (
        UPDATE {$qSchema}.deliveries d
           SET state = 'leased',
               attempts = d.attempts + 1,
               lease_token = uuidv7(),
               lease_expires_at = v_expires,
               lease_holder = p_worker_id,
               worker_lease_key = p_lease_key,
               worker_fencing_token = p_fencing_token,
               updated_at = v_now
          FROM candidates c
         WHERE d.created_at = c.created_at
           AND d.id = c.id
        RETURNING d.*
    )
    SELECT
        l.id AS delivery_id,
        l.created_at AS delivery_created_at,
        e.event_id,
        e.created_at AS event_created_at,
        e.event_type,
        e.schema_version,
        e.occurred_at,
        e.producer_cell,
        e.routing_scope,
        e.account_id,
        e.company_id,
        e.origin_scope_type,
        e.origin_scope_id,
        e.actor_type,
        e.actor_id,
        e.active_role_id,
        l.stream_key,
        l.stream_seq,
        e.revision,
        e.payload_jcs,
        e.payload_digest,
        e.traceparent,
        e.causation_id,
        e.correlation_id,
        l.attempts,
        l.out_of_order_deferrals,
        l.lease_token,
        l.lease_expires_at,
        COALESCE(csc.last_acked_seq, 0::bigint) AS last_acked_seq,
        (
            SELECT MIN(o.stream_seq)
              FROM {$qSchema}.deliveries o
             WHERE o.consumer_name = l.consumer_name
               AND o.stream_key = l.stream_key
               AND o.state IN ('pending', 'leased')
               AND NOT (o.created_at = l.created_at AND o.id = l.id)
               AND (o.state = 'pending' OR o.lease_holder IS DISTINCT FROM p_worker_id)
        ) AS min_other_active_seq
      FROM leased l
      JOIN {$qSchema}.events e
        ON e.created_at = l.event_created_at
       AND e.event_id = l.event_id
      LEFT JOIN {$qSchema}.consumer_stream_cursors csc
        ON csc.consumer_name = l.consumer_name
       AND csc.stream_key = l.stream_key
     ORDER BY l.stream_key ASC, l.stream_seq ASC, l.created_at ASC;
END;
\$\$;

CREATE OR REPLACE FUNCTION {$qSchema}.ackdelivery(
    p_created_at timestamptz(6),
    p_delivery_id uuid,
    p_lease_token uuid,
    p_lease_key text DEFAULT NULL,
    p_fencing_token bigint DEFAULT NULL
) RETURNS boolean
LANGUAGE plpgsql
SECURITY DEFINER
SET search_path = pg_catalog, {$qSchema}, pg_temp
AS \$\$
DECLARE
    v_now timestamptz(6);
    v_consumer text;
    v_event_id uuid;
    v_event_created_at timestamptz(6);
    v_stream_key varchar(191);
    v_stream_seq bigint;
BEGIN
    v_now := pg_catalog.clock_timestamp();

    {$lockSettlementSql}
    UPDATE {$qSchema}.deliveries d
       SET state = 'acked',
           acked_at = v_now,
           lease_token = NULL,
           lease_expires_at = NULL,
           lease_holder = NULL,
           worker_lease_key = NULL,
           worker_fencing_token = NULL,
           updated_at = v_now
      FROM settlement_lease l
     WHERE d.created_at = l.created_at
       AND d.id = l.id
       AND l.lease_expires_at > pg_catalog.clock_timestamp()
       AND l.worker_expires_at > pg_catalog.clock_timestamp()
    RETURNING d.consumer_name, d.event_id, d.event_created_at, d.stream_key, d.stream_seq
         INTO v_consumer, v_event_id, v_event_created_at, v_stream_key, v_stream_seq;

    IF NOT FOUND THEN
        RETURN false;
    END IF;

    INSERT INTO {$qSchema}.carrier_inbox (
        consumer_name, event_id, stream_key, stream_seq, processed_at
    ) VALUES (
        v_consumer, v_event_id, v_stream_key, v_stream_seq, v_now
    )
    ON CONFLICT (consumer_name, event_id) DO NOTHING;

    INSERT INTO {$qSchema}.consumer_stream_cursors (
        consumer_name, stream_key, last_acked_seq, updated_at
    ) VALUES (
        v_consumer, v_stream_key, v_stream_seq, v_now
    )
    ON CONFLICT (consumer_name, stream_key) DO UPDATE
       SET last_acked_seq = GREATEST({$qSchema}.consumer_stream_cursors.last_acked_seq, EXCLUDED.last_acked_seq),
           updated_at = v_now;

    UPDATE {$qSchema}.events e
       SET published_at = COALESCE(e.published_at, v_now)
     WHERE e.created_at = v_event_created_at
       AND e.event_id = v_event_id
       AND NOT EXISTS (
           SELECT 1
             FROM {$qSchema}.deliveries rem
            WHERE rem.event_created_at = v_event_created_at
              AND rem.event_id = v_event_id
              AND rem.state IN ('pending', 'leased')
       );

    RETURN true;
END;
\$\$;

CREATE OR REPLACE FUNCTION {$qSchema}.releasedelivery(
    p_created_at timestamptz(6),
    p_delivery_id uuid,
    p_lease_token uuid,
    p_defer_seconds integer DEFAULT 1,
    p_max_deferrals integer DEFAULT 120,
    p_lease_key text DEFAULT NULL,
    p_fencing_token bigint DEFAULT NULL
) RETURNS TABLE (
    released boolean,
    new_state text,
    out_of_order_deferrals integer,
    attempts integer
)
LANGUAGE plpgsql
SECURITY DEFINER
SET search_path = pg_catalog, {$qSchema}, pg_temp
AS \$\$
DECLARE
    v_now timestamptz(6);
    v_max_def integer;
    v_new_state text;
    v_deferrals integer;
    v_attempts integer;
BEGIN
    v_now := pg_catalog.clock_timestamp();
    v_max_def := GREATEST(1, COALESCE(p_max_deferrals, 120));

    {$lockSettlementSql}
    UPDATE {$qSchema}.deliveries d
       SET attempts = GREATEST(0, d.attempts - 1),
           out_of_order_deferrals = d.out_of_order_deferrals + 1,
           state = CASE
               WHEN d.out_of_order_deferrals + 1 >= v_max_def THEN 'dead_letter'
               ELSE 'pending'
           END,
           dead_lettered_at = CASE
               WHEN d.out_of_order_deferrals + 1 >= v_max_def THEN v_now
               ELSE NULL
           END,
           dlq_reason = CASE
               WHEN d.out_of_order_deferrals + 1 >= v_max_def THEN 'out_of_order_timeout'
               ELSE d.dlq_reason
           END,
           available_at = v_now + pg_catalog.make_interval(secs => GREATEST(0, COALESCE(p_defer_seconds, 1))),
           lease_token = NULL,
           lease_expires_at = NULL,
           lease_holder = NULL,
           worker_lease_key = NULL,
           worker_fencing_token = NULL,
           updated_at = v_now
      FROM settlement_lease l
     WHERE d.created_at = l.created_at
       AND d.id = l.id
       AND l.lease_expires_at > pg_catalog.clock_timestamp()
       AND l.worker_expires_at > pg_catalog.clock_timestamp()
    RETURNING d.state, d.out_of_order_deferrals, d.attempts
         INTO v_new_state, v_deferrals, v_attempts;

    IF NOT FOUND THEN
        RETURN QUERY SELECT false, NULL::text, 0, 0;
        RETURN;
    END IF;

    RETURN QUERY SELECT true, v_new_state, v_deferrals, v_attempts;
END;
\$\$;

CREATE OR REPLACE FUNCTION {$qSchema}.faildelivery(
    p_created_at timestamptz(6),
    p_delivery_id uuid,
    p_lease_token uuid,
    p_backoff_seconds integer DEFAULT 2,
    p_error_code text DEFAULT NULL,
    p_error_detail text DEFAULT NULL,
    p_lease_key text DEFAULT NULL,
    p_fencing_token bigint DEFAULT NULL
) RETURNS TABLE (
    recorded boolean,
    new_state text,
    attempts integer
)
LANGUAGE plpgsql
SECURITY DEFINER
SET search_path = pg_catalog, {$qSchema}, pg_temp
AS \$\$
DECLARE
    v_now timestamptz(6);
    v_new_state text;
    v_attempts integer;
    v_event_id uuid;
    v_event_created_at timestamptz(6);
BEGIN
    v_now := pg_catalog.clock_timestamp();

    {$lockSettlementSql}
    UPDATE {$qSchema}.deliveries d
       SET state = CASE WHEN d.attempts >= {$maxAttempts} THEN 'dead_letter' ELSE 'pending' END,
           dead_lettered_at = CASE WHEN d.attempts >= {$maxAttempts} THEN v_now ELSE NULL END,
           dlq_reason = CASE
               WHEN d.attempts >= {$maxAttempts} THEN COALESCE(NULLIF(p_error_code, ''), 'max_attempts_exceeded')
               ELSE d.dlq_reason
           END,
           available_at = v_now + pg_catalog.make_interval(secs => GREATEST(0, COALESCE(p_backoff_seconds, 2))),
           last_error_code = p_error_code,
           last_error_detail = pg_catalog.left(COALESCE(p_error_detail, ''), 512),
           lease_token = NULL,
           lease_expires_at = NULL,
           lease_holder = NULL,
           worker_lease_key = NULL,
           worker_fencing_token = NULL,
           updated_at = v_now
      FROM settlement_lease l
     WHERE d.created_at = l.created_at
       AND d.id = l.id
       AND l.lease_expires_at > pg_catalog.clock_timestamp()
       AND l.worker_expires_at > pg_catalog.clock_timestamp()
    RETURNING d.state, d.attempts, d.event_id, d.event_created_at
         INTO v_new_state, v_attempts, v_event_id, v_event_created_at;

    IF NOT FOUND THEN
        RETURN QUERY SELECT false, NULL::text, 0;
        RETURN;
    END IF;

    IF v_new_state = 'dead_letter' THEN
        UPDATE {$qSchema}.events e
           SET published_at = COALESCE(e.published_at, v_now)
         WHERE e.created_at = v_event_created_at
           AND e.event_id = v_event_id
           AND NOT EXISTS (
               SELECT 1
                 FROM {$qSchema}.deliveries rem
                WHERE rem.event_created_at = v_event_created_at
                  AND rem.event_id = v_event_id
                  AND rem.state IN ('pending', 'leased')
           );
    END IF;

    RETURN QUERY SELECT true, v_new_state, v_attempts;
END;
\$\$;

CREATE OR REPLACE FUNCTION {$qSchema}.consumer_diagnostics_v1()
RETURNS TABLE (
    unpublished_events_count bigint,
    pending_deliveries_count bigint,
    leased_deliveries_count bigint,
    dead_letter_deliveries_count bigint,
    pending_intents_count bigint,
    uncertain_intents_count bigint,
    oldest_pending_age_ms bigint,
    total_out_of_order_deferrals bigint
)
LANGUAGE sql
STABLE
SECURITY DEFINER
SET search_path = pg_catalog, {$qSchema}, pg_temp
AS \$\$
    WITH now_ts AS (
        SELECT pg_catalog.clock_timestamp() AS ts
    ),
    ev AS (
        SELECT count(*)::bigint AS unpublished_cnt,
               MIN(created_at) AS min_ev_created
          FROM {$qSchema}.events
         WHERE published_at IS NULL
    ),
    dlv AS (
        SELECT
            count(*) FILTER (WHERE state = 'pending')::bigint AS pending_cnt,
            count(*) FILTER (WHERE state = 'leased')::bigint AS leased_cnt,
            count(*) FILTER (WHERE state = 'dead_letter')::bigint AS dlq_cnt,
            COALESCE(SUM(out_of_order_deferrals), 0)::bigint AS total_deferrals,
            MIN(created_at) FILTER (WHERE state = 'pending') AS min_dlv_created
          FROM {$qSchema}.deliveries
    ),
    intents AS (
        SELECT
            count(*) FILTER (WHERE state = 'pending')::bigint AS pending_cnt,
            count(*) FILTER (WHERE state = 'uncertain')::bigint AS uncertain_cnt
          FROM {$qSchema}.carrier_intents
    ),
    oldest AS (
        SELECT LEAST(ev.min_ev_created, dlv.min_dlv_created) AS oldest_ts
          FROM ev, dlv
    )
    SELECT
        ev.unpublished_cnt,
        dlv.pending_cnt,
        dlv.leased_cnt,
        dlv.dlq_cnt,
        intents.pending_cnt,
        intents.uncertain_cnt,
        CASE
            WHEN oldest.oldest_ts IS NULL THEN 0::bigint
            ELSE GREATEST(0::bigint, FLOOR(EXTRACT(EPOCH FROM (now_ts.ts - oldest.oldest_ts)) * 1000)::bigint)
        END AS oldest_pending_age_ms,
        dlv.total_deferrals
      FROM now_ts, ev, dlv, intents, oldest;
\$\$;

CREATE OR REPLACE FUNCTION {$qSchema}.sweep_unpublished_events_v1(
    p_stale_seconds integer DEFAULT 30,
    p_limit integer DEFAULT 1000
) RETURNS TABLE (
    event_id uuid,
    account_id uuid,
    created_at timestamptz(6),
    occurred_at_ms bigint
)
LANGUAGE sql
STABLE
SECURITY DEFINER
SET search_path = pg_catalog, {$qSchema}, pg_temp
AS \$\$
    SELECT
        e.event_id,
        e.account_id,
        e.created_at,
        FLOOR(EXTRACT(EPOCH FROM e.occurred_at) * 1000)::bigint AS occurred_at_ms
      FROM {$qSchema}.events e
     WHERE e.published_at IS NULL
       AND e.created_at < pg_catalog.clock_timestamp() - pg_catalog.make_interval(secs => GREATEST(0, COALESCE(p_stale_seconds, 30)))
     ORDER BY e.created_at ASC
     LIMIT LEAST(GREATEST(COALESCE(p_limit, 1000), 1), 5000);
\$\$;

CREATE OR REPLACE FUNCTION {$qSchema}.mark_event_published_v1(
    p_created_at timestamptz(6),
    p_event_id uuid
) RETURNS boolean
LANGUAGE plpgsql
SECURITY DEFINER
SET search_path = pg_catalog, {$qSchema}, pg_temp
AS \$\$
BEGIN
    UPDATE {$qSchema}.events e
       SET published_at = COALESCE(e.published_at, pg_catalog.clock_timestamp())
     WHERE e.created_at = p_created_at
       AND e.event_id = p_event_id
       AND e.published_at IS NULL;

    RETURN FOUND;
END;
\$\$;

CREATE OR REPLACE FUNCTION {$qSchema}.replay_dlq_v1(
    p_delivery_ids uuid[],
    p_operator_id uuid,
    p_reason text
) RETURNS integer
LANGUAGE plpgsql
SECURITY DEFINER
SET search_path = pg_catalog, {$qSchema}, pg_temp
AS \$\$
DECLARE
    v_now timestamptz(6);
    v_replayed integer;
BEGIN
    IF p_delivery_ids IS NULL OR pg_catalog.cardinality(p_delivery_ids) = 0 THEN
        RETURN 0;
    END IF;
    IF pg_catalog.cardinality(p_delivery_ids) > 100 THEN
        RAISE EXCEPTION 'DLQ replay batch cannot exceed 100 deliveries per call.' USING ERRCODE = '22023';
    END IF;

    v_now := pg_catalog.clock_timestamp();

    WITH replayed AS (
        UPDATE {$qSchema}.deliveries d
           SET state = 'pending',
               attempts = 0,
               out_of_order_deferrals = 0,
               dead_lettered_at = NULL,
               dlq_reason = NULL,
               lease_token = NULL,
               lease_expires_at = NULL,
               lease_holder = NULL,
               worker_lease_key = NULL,
               worker_fencing_token = NULL,
               available_at = v_now,
               updated_at = v_now
         WHERE d.id = ANY(p_delivery_ids)
           AND d.state = 'dead_letter'
        RETURNING d.event_created_at, d.event_id
    ),
    reopened AS (
        UPDATE {$qSchema}.events e
           SET published_at = NULL
          FROM replayed r
         WHERE e.created_at = r.event_created_at
           AND e.event_id = r.event_id
    )
    SELECT pg_catalog.count(*) INTO v_replayed FROM replayed;

    INSERT INTO {$qSchema}.carrier_audit (action, operator_id, target_ids, reason, created_at)
    VALUES ('replay_dlq', p_operator_id, p_delivery_ids, COALESCE(p_reason, 'operator_replay'), v_now);

    RETURN v_replayed;
END;
\$\$;

CREATE OR REPLACE FUNCTION {$qSchema}.enqueue_intent_v1(
    p_id uuid,
    p_account_id uuid,
    p_scope_id uuid,
    p_intent_kind text,
    p_idempotency_key varchar(128),
    p_operation_id uuid,
    p_input_digest varchar(96),
    p_payload_jcs jsonb,
    p_expires_at timestamptz(6) DEFAULT NULL
) RETURNS TABLE (
    id uuid,
    account_id uuid,
    scope_id uuid,
    intent_kind text,
    idempotency_key varchar(128),
    operation_id uuid,
    input_digest varchar(96),
    payload_jcs jsonb,
    state text,
    attempts integer,
    fencing_token bigint,
    lease_token uuid,
    lease_expires_at timestamptz(6),
    expires_at timestamptz(6),
    remote_replayed boolean
)
LANGUAGE plpgsql
SECURITY DEFINER
SET search_path = pg_catalog, {$qSchema}, pg_temp
AS \$\$
#variable_conflict use_column
DECLARE
    v_existing {$qSchema}.carrier_intents%ROWTYPE;
    v_now timestamptz(6);
BEGIN
    v_now := pg_catalog.clock_timestamp();

    INSERT INTO {$qSchema}.carrier_intents AS ci (
        id, account_id, scope_id, intent_kind, idempotency_key, operation_id,
        input_digest, payload_jcs, state, available_at, expires_at, created_at, updated_at
    ) VALUES (
        p_id, p_account_id, p_scope_id, p_intent_kind, p_idempotency_key, p_operation_id,
        p_input_digest, p_payload_jcs, 'pending', v_now, p_expires_at, v_now, v_now
    )
    ON CONFLICT (account_id, idempotency_key) DO NOTHING
    RETURNING ci.* INTO v_existing;

    IF NOT FOUND THEN
        SELECT ci.* INTO STRICT v_existing
          FROM {$qSchema}.carrier_intents ci
         WHERE ci.account_id = p_account_id
           AND ci.idempotency_key = p_idempotency_key
         FOR UPDATE;
    END IF;

    IF v_existing.scope_id IS DISTINCT FROM p_scope_id THEN
        RAISE EXCEPTION 'Intent scope mismatch for idempotency_key "%"', p_idempotency_key USING ERRCODE = '22023';
    END IF;
    IF v_existing.intent_kind IS DISTINCT FROM p_intent_kind THEN
        RAISE EXCEPTION 'Intent kind mismatch for idempotency_key "%"', p_idempotency_key USING ERRCODE = '22023';
    END IF;
    IF v_existing.input_digest IS DISTINCT FROM p_input_digest THEN
        RAISE EXCEPTION 'Intent input_digest mismatch for idempotency_key "%"', p_idempotency_key USING ERRCODE = '22023';
    END IF;

    RETURN QUERY SELECT
        v_existing.id, v_existing.account_id, v_existing.scope_id, v_existing.intent_kind,
        v_existing.idempotency_key, v_existing.operation_id, v_existing.input_digest, v_existing.payload_jcs,
        v_existing.state, v_existing.attempts, v_existing.fencing_token, v_existing.lease_token,
        v_existing.lease_expires_at, v_existing.expires_at, v_existing.remote_replayed;
END;
\$\$;

CREATE OR REPLACE FUNCTION {$qSchema}.expire_submitting_intents_v1(
    p_limit integer DEFAULT 100
) RETURNS integer
LANGUAGE plpgsql
SECURITY DEFINER
SET search_path = pg_catalog, {$qSchema}, pg_temp
AS \$\$
DECLARE
    v_now timestamptz(6);
    v_updated integer;
BEGIN
    v_now := pg_catalog.clock_timestamp();

    WITH expired AS (
        SELECT ci.id
          FROM {$qSchema}.carrier_intents ci
         WHERE ci.state = 'submitting'
           AND ci.lease_expires_at <= v_now
         ORDER BY ci.lease_expires_at ASC
         LIMIT LEAST(GREATEST(COALESCE(p_limit, 100), 1), 1000)
           FOR UPDATE OF ci SKIP LOCKED
    )
    UPDATE {$qSchema}.carrier_intents ci
       SET state = 'uncertain',
           lease_token = NULL,
           lease_expires_at = NULL,
           last_error_code = COALESCE(ci.last_error_code, 'submitting_lease_expired'),
           updated_at = v_now
      FROM expired
     WHERE ci.id = expired.id;

    GET DIAGNOSTICS v_updated = ROW_COUNT;
    RETURN v_updated;
END;
\$\$;

CREATE OR REPLACE FUNCTION {$qSchema}.claim_intents_v1(
    p_state text DEFAULT 'pending',
    p_limit integer DEFAULT 1,
    p_lease_ttl_seconds integer DEFAULT 30
) RETURNS TABLE (
    id uuid,
    account_id uuid,
    scope_id uuid,
    intent_kind text,
    idempotency_key varchar(128),
    operation_id uuid,
    input_digest varchar(96),
    payload_jcs jsonb,
    state text,
    attempts integer,
    fencing_token bigint,
    lease_token uuid,
    lease_expires_at timestamptz(6),
    expires_at timestamptz(6),
    remote_replayed boolean
)
LANGUAGE plpgsql
SECURITY DEFINER
SET search_path = pg_catalog, {$qSchema}, pg_temp
AS \$\$
DECLARE
    v_now timestamptz(6);
    v_expires timestamptz(6);
    v_safe_limit integer;
BEGIN
    IF p_state NOT IN ('pending', 'uncertain') THEN
        RAISE EXCEPTION 'claim_intents_v1 only accepts pending or uncertain state.' USING ERRCODE = '22023';
    END IF;

    v_now := pg_catalog.clock_timestamp();
    v_expires := v_now + pg_catalog.make_interval(secs => GREATEST(1, COALESCE(p_lease_ttl_seconds, 30)));
    v_safe_limit := LEAST(GREATEST(COALESCE(p_limit, 1), 1), 100);

    RETURN QUERY
    WITH candidates AS (
        SELECT ci.id
          FROM {$qSchema}.carrier_intents ci
         WHERE ci.state = p_state
           AND (p_state <> 'pending' OR ci.available_at <= v_now)
           AND (ci.lease_expires_at IS NULL OR ci.lease_expires_at <= v_now)
         ORDER BY ci.available_at ASC, ci.created_at ASC
         LIMIT v_safe_limit
           FOR UPDATE OF ci SKIP LOCKED
    )
    UPDATE {$qSchema}.carrier_intents ci
       SET state = CASE WHEN p_state = 'pending' THEN 'submitting' ELSE 'uncertain' END,
           attempts = ci.attempts + 1,
           fencing_token = ci.fencing_token + 1,
           lease_token = uuidv7(),
           lease_expires_at = v_expires,
           updated_at = v_now
      FROM candidates
     WHERE ci.id = candidates.id
    RETURNING
        ci.id, ci.account_id, ci.scope_id, ci.intent_kind,
        ci.idempotency_key, ci.operation_id, ci.input_digest, ci.payload_jcs,
        ci.state, ci.attempts, ci.fencing_token, ci.lease_token,
        ci.lease_expires_at, ci.expires_at, ci.remote_replayed;
END;
\$\$;

CREATE OR REPLACE FUNCTION {$qSchema}.transition_intent_v1(
    p_id uuid,
    p_expected_state text,
    p_lease_token uuid,
    p_fencing_token bigint,
    p_target_state text,
    p_remote_replayed boolean DEFAULT NULL,
    p_remote_receipt_json jsonb DEFAULT NULL,
    p_error_code text DEFAULT NULL,
    p_error_redacted text DEFAULT NULL
) RETURNS boolean
LANGUAGE plpgsql
SECURITY DEFINER
SET search_path = pg_catalog, {$qSchema}, pg_temp
AS \$\$
DECLARE
    v_now timestamptz(6);
BEGIN
    IF p_expected_state IN ('submitting', 'uncertain') AND p_target_state = 'pending' THEN
        RAISE EXCEPTION 'Forbidden intent transition % -> pending.', p_expected_state USING ERRCODE = '22023';
    END IF;
    IF p_target_state NOT IN ('submitting', 'completed', 'published', 'uncertain', 'superseded', 'expired_stale', 'dead_letter', 'failed') THEN
        RAISE EXCEPTION 'Invalid target intent state "%".', p_target_state USING ERRCODE = '22023';
    END IF;

    v_now := pg_catalog.clock_timestamp();

    UPDATE {$qSchema}.carrier_intents ci
       SET state = p_target_state,
           lease_token = NULL,
           lease_expires_at = NULL,
           remote_replayed = COALESCE(p_remote_replayed, ci.remote_replayed),
           remote_receipt_json = COALESCE(p_remote_receipt_json, ci.remote_receipt_json),
           last_error_code = p_error_code,
           last_error_redacted = pg_catalog.left(COALESCE(p_error_redacted, ''), 512),
           updated_at = v_now
     WHERE ci.id = p_id
       AND ci.state = p_expected_state
       AND ci.lease_token = p_lease_token
       AND ci.fencing_token = p_fencing_token;

    RETURN FOUND;
END;
\$\$;

CREATE OR REPLACE FUNCTION {$qSchema}.allocate_effect_v1(
    p_id uuid,
    p_account_id uuid,
    p_scope_id uuid,
    p_effect_kind text,
    p_idempotency_key varchar(128),
    p_operation_id uuid,
    p_input_digest varchar(96),
    p_initial_status text DEFAULT 'pending_local'
) RETURNS TABLE (
    id uuid,
    account_id uuid,
    scope_id uuid,
    effect_kind text,
    idempotency_key varchar(128),
    operation_id uuid,
    input_digest varchar(96),
    status text,
    remote_replayed boolean,
    remote_status smallint
)
LANGUAGE plpgsql
SECURITY DEFINER
SET search_path = pg_catalog, {$qSchema}, pg_temp
AS \$\$
#variable_conflict use_column
DECLARE
    v_existing {$qSchema}.effects%ROWTYPE;
    v_now timestamptz(6);
BEGIN
    v_now := pg_catalog.clock_timestamp();

    INSERT INTO {$qSchema}.effects AS ef (
        id, account_id, scope_id, effect_kind, idempotency_key, operation_id,
        input_digest, status, created_at, updated_at
    ) VALUES (
        p_id, p_account_id, p_scope_id, p_effect_kind, p_idempotency_key, p_operation_id,
        p_input_digest, p_initial_status, v_now, v_now
    )
    ON CONFLICT (account_id, effect_kind, idempotency_key) DO NOTHING
    RETURNING ef.* INTO v_existing;

    IF NOT FOUND THEN
        SELECT ef.* INTO STRICT v_existing
          FROM {$qSchema}.effects ef
         WHERE ef.account_id = p_account_id
           AND ef.effect_kind = p_effect_kind
           AND ef.idempotency_key = p_idempotency_key
         FOR UPDATE;
    END IF;

    IF v_existing.scope_id IS DISTINCT FROM p_scope_id THEN
        RAISE EXCEPTION 'Effect scope mismatch for idempotency_key "%"', p_idempotency_key USING ERRCODE = '22023';
    END IF;
    IF v_existing.input_digest IS DISTINCT FROM p_input_digest THEN
        RAISE EXCEPTION 'Effect input_digest mismatch for idempotency_key "%"', p_idempotency_key USING ERRCODE = '22023';
    END IF;

    RETURN QUERY SELECT
        v_existing.id, v_existing.account_id, v_existing.scope_id, v_existing.effect_kind,
        v_existing.idempotency_key, v_existing.operation_id, v_existing.input_digest,
        v_existing.status, v_existing.remote_replayed, v_existing.remote_status;
END;
\$\$;

CREATE OR REPLACE FUNCTION {$qSchema}.finalize_effect_cas_v1(
    p_id uuid,
    p_scope_id uuid,
    p_expected_status text,
    p_operation_id uuid,
    p_target_status text,
    p_remote_replayed boolean DEFAULT false,
    p_remote_status smallint DEFAULT NULL,
    p_result_json jsonb DEFAULT NULL,
    p_error_code text DEFAULT NULL
) RETURNS TABLE (
    applied boolean,
    already_finalized boolean,
    current_status text
)
LANGUAGE plpgsql
SECURITY DEFINER
SET search_path = pg_catalog, {$qSchema}, pg_temp
AS \$\$
DECLARE
    v_now timestamptz(6);
    v_row {$qSchema}.effects%ROWTYPE;
BEGIN
    v_now := pg_catalog.clock_timestamp();

    SELECT * INTO v_row
      FROM {$qSchema}.effects ef
     WHERE ef.id = p_id
       AND ef.operation_id = p_operation_id
     FOR UPDATE;

    IF NOT FOUND THEN
        RETURN QUERY SELECT false, false, NULL::text;
        RETURN;
    END IF;

    IF v_row.scope_id IS DISTINCT FROM p_scope_id THEN
        RETURN QUERY SELECT false, false, v_row.status;
        RETURN;
    END IF;

    IF v_row.status = p_expected_status THEN
        UPDATE {$qSchema}.effects ef
           SET status = p_target_status,
               remote_replayed = (ef.remote_replayed OR COALESCE(p_remote_replayed, false)),
               remote_status = COALESCE(p_remote_status, ef.remote_status),
               result_json = COALESCE(p_result_json, ef.result_json),
               error_code = p_error_code,
               updated_at = v_now,
               completed_at = CASE
                   WHEN p_target_status IN ('mark_recorded', 'archive_completed', 'completed')
                       THEN COALESCE(ef.completed_at, v_now)
                   ELSE ef.completed_at
               END
         WHERE ef.id = p_id
           AND ef.scope_id IS NOT DISTINCT FROM p_scope_id
           AND ef.status = p_expected_status
           AND ef.operation_id = p_operation_id;

        RETURN QUERY SELECT true, false, p_target_status;
        RETURN;
    END IF;

    IF v_row.status = p_target_status THEN
        IF COALESCE(p_remote_replayed, false) AND NOT v_row.remote_replayed THEN
            UPDATE {$qSchema}.effects ef
               SET remote_replayed = true,
                   updated_at = v_now
             WHERE ef.id = p_id
               AND ef.operation_id = p_operation_id;
        END IF;

        RETURN QUERY SELECT false, true, v_row.status;
        RETURN;
    END IF;

    RETURN QUERY SELECT false, false, v_row.status;
END;
\$\$;
SQL;
        }

        /**
         * @param  list<string>  $executeRoles  Publisher roles.
         * @param  list<string>  $workerRoles
         * @param  list<string>  $operatorRoles
         * @param  list<string>  $utilityReadRoles
         */
        private function buildOwnershipAndGrantsSql(
            string $qSchema,
            ?string $ownerRole,
            array $executeRoles,
            array $workerRoles,
            array $operatorRoles,
            array $utilityReadRoles,
            ?string $migratorRole,
            ?string $maintenanceRole,
        ): string {
            $lines = [];
            $lines[] = "REVOKE ALL ON SCHEMA {$qSchema} FROM PUBLIC;";
            $lines[] = "REVOKE ALL ON ALL TABLES IN SCHEMA {$qSchema} FROM PUBLIC;";
            $lines[] = "REVOKE ALL ON ALL SEQUENCES IN SCHEMA {$qSchema} FROM PUBLIC;";

            $publisherRoutines = [
                'publish_event_v1(uuid,text,text,text,text,bigint,uuid,uuid,text,text,text,uuid,uuid,bigint,jsonb,varchar,varchar,uuid,uuid,timestamptz,jsonb,text[],integer)',
                'enqueue_outbox_v1(uuid,text,text,text,text,bigint,uuid,uuid,text,text,text,uuid,uuid,bigint,jsonb,varchar,varchar,uuid,uuid,timestamptz,jsonb,integer)',
                'enqueue_intent_v1(uuid,uuid,uuid,text,varchar,uuid,varchar,jsonb,timestamptz)',
                'allocate_effect_v1(uuid,uuid,uuid,text,varchar,uuid,varchar,text)',
                'finalize_effect_cas_v1(uuid,uuid,text,uuid,text,boolean,smallint,jsonb,text)',
            ];

            $workerRoutines = [
                'appendevt(uuid,text[])',
                'enqueue_deliveries_v1(timestamptz,uuid,text[])',
                'acquire_worker_lease_v1(text,text,integer)',
                'renew_worker_lease_v1(text,text,bigint,integer)',
                'release_worker_lease_v1(text,text,bigint)',
                'verify_worker_lease_v1(text,bigint)',
                'claim_deliveries_v1(text,text,integer,integer,text,bigint)',
                'ackdelivery(timestamptz,uuid,uuid,text,bigint)',
                'releasedelivery(timestamptz,uuid,uuid,integer,integer,text,bigint)',
                'faildelivery(timestamptz,uuid,uuid,integer,text,text,text,bigint)',
                'consumer_diagnostics_v1()',
                'sweep_unpublished_events_v1(integer,integer)',
                'mark_event_published_v1(timestamptz,uuid)',
                'expire_submitting_intents_v1(integer)',
                'claim_intents_v1(text,integer,integer)',
                'transition_intent_v1(uuid,text,uuid,bigint,text,boolean,jsonb,text,text)',
                'allocate_effect_v1(uuid,uuid,uuid,text,varchar,uuid,varchar,text)',
                'finalize_effect_cas_v1(uuid,uuid,text,uuid,text,boolean,smallint,jsonb,text)',
            ];

            $operatorRoutines = [
                'consumer_diagnostics_v1()',
                'replay_dlq_v1(uuid[],uuid,text)',
            ];

            if ($ownerRole !== null) {
                $qOwner = self::quoteIdent($ownerRole);
                $lines[] = "ALTER SCHEMA {$qSchema} OWNER TO {$qOwner};";
                foreach (['events', 'deliveries', 'consumer_stream_cursors', 'worker_leases', 'carrier_outbox', 'carrier_inbox', 'carrier_intents', 'carrier_audit', 'effects'] as $tbl) {
                    $lines[] = "ALTER TABLE {$qSchema}.{$tbl} OWNER TO {$qOwner};";
                }
            }

            $routineRoles = array_values(array_unique(array_merge($executeRoles, $workerRoles, $operatorRoles)));
            $revokeFrom = implode(', ', array_merge(['PUBLIC'], array_map(self::quoteIdent(...), $routineRoles)));
            foreach (array_unique(array_merge($publisherRoutines, $workerRoutines, $operatorRoutines)) as $sig) {
                if ($ownerRole !== null) {
                    $qOwner = self::quoteIdent($ownerRole);
                    $lines[] = "ALTER FUNCTION {$qSchema}.{$sig} OWNER TO {$qOwner};";
                }
                $lines[] = "REVOKE ALL ON FUNCTION {$qSchema}.{$sig} FROM {$revokeFrom};";
            }

            $allRuntimeAndWorker = array_values(array_unique(array_filter(
                array_merge($routineRoles, $maintenanceRole !== null ? [$maintenanceRole] : [], $migratorRole !== null ? [$migratorRole] : [])
            )));

            if ($allRuntimeAndWorker !== []) {
                $roleList = implode(', ', array_map(self::quoteIdent(...), $allRuntimeAndWorker));
                $lines[] = "GRANT USAGE ON SCHEMA {$qSchema} TO {$roleList};";
            }

            foreach ([[$executeRoles, $publisherRoutines], [$workerRoles, $workerRoutines], [$operatorRoles, $operatorRoutines]] as [$roles, $routines]) {
                if ($roles === []) {
                    continue;
                }
                $execList = implode(', ', array_map(self::quoteIdent(...), array_unique($roles)));
                foreach ($routines as $sig) {
                    $lines[] = "GRANT EXECUTE ON FUNCTION {$qSchema}.{$sig} TO {$execList};";
                }
            }

            if ($utilityReadRoles !== []) {
                $utilList = implode(', ', array_map(self::quoteIdent(...), array_values(array_unique($utilityReadRoles))));
                $lines[] = "GRANT USAGE ON SCHEMA {$qSchema} TO {$utilList};";
                $lines[] = "GRANT SELECT ON ALL TABLES IN SCHEMA {$qSchema} TO {$utilList};";
                $lines[] = "GRANT USAGE, SELECT ON ALL SEQUENCES IN SCHEMA {$qSchema} TO {$utilList};";

                $defRoles = array_values(array_unique(array_filter([$ownerRole, $migratorRole, $maintenanceRole])));
                foreach ($defRoles as $defRole) {
                    $qDef = self::quoteIdent($defRole);
                    $lines[] = "ALTER DEFAULT PRIVILEGES FOR ROLE {$qDef} IN SCHEMA {$qSchema} GRANT SELECT ON TABLES TO {$utilList};";
                    $lines[] = "ALTER DEFAULT PRIVILEGES FOR ROLE {$qDef} IN SCHEMA {$qSchema} GRANT USAGE, SELECT ON SEQUENCES TO {$utilList};";
                }
            }

            return implode("\n", $lines)."\n";
        }

        private static function assertIdentifier(string $value, string $label): void
        {
            if (preg_match(self::IDENTIFIER_PATTERN, $value) !== 1) {
                throw new InvalidArgumentException(sprintf('Invalid PostgreSQL identifier for %s: "%s".', $label, $value));
            }
        }

        private static function assertCellName(string $value): void
        {
            if (preg_match(self::CELL_PATTERN, $value) !== 1) {
                throw new InvalidArgumentException(sprintf('Invalid cell identifier: "%s".', $value));
            }
        }

        private static function quoteIdent(string $identifier): string
        {
            return '"'.$identifier.'"';
        }
    }
}

if (! class_exists(IntegrationPartitionMaintenanceMigration::class, false)) {
    /**
     * Non-transactional Laravel migration executing concurrent partition detach maintenance.
     */
    class IntegrationPartitionMaintenanceMigration extends Migration
    {
        public $withinTransaction = false;

        public function __construct(
            private readonly IntegrationSchemaInstaller $installer,
            private readonly DateTimeImmutable $cutoffDateUtc,
            private readonly string $schema = 'integration',
            private readonly bool $dropAfterDetach = false,
            private readonly ?ConnectionInterface $db = null,
            private readonly ?string $connectionName = null,
        ) {
            if ($this->connectionName !== null) {
                $this->connection = $this->connectionName;
            }
        }

        public function up(): void
        {
            $conn = $this->db ?? DB::connection($this->getConnection());
            $this->installer->detachExpiredPartitionsConcurrently(
                db: $conn,
                cutoffDateUtc: $this->cutoffDateUtc,
                schema: $this->schema,
                dropAfterDetach: $this->dropAfterDetach,
            );
        }
    }
}

return new IntegrationSchemaInstaller();
