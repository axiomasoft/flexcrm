<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Provisioning\Infrastructure\Migrations;

use FlexCrm\DbVerify\GrantsApplier;
use FlexCrm\DbVerify\RoleMatrixVerifier;
use FlexCrm\Modules\Provisioning\Domain\ClusterRoleCatalog;
use FlexCrm\Modules\Provisioning\Infrastructure\Postgres\PostgresRoleProvisioner;
use InvalidArgumentException;
use PDO;
use RuntimeException;
use Throwable;

/**
 * 4-phase Expand-and-Contract zero-downtime cutover runner for migrating existing
 * `acc_<hex>` tenant databases from legacy `comms` / `social` / `comms_social_*`
 * to isolated `messenger` + `notifications` (`messenger_*`) and `feed` + `audit` (`feed_*`).
 */
final readonly class MessengerFeedCutoverRunner
{
    /** @var list<string> */
    public const array LEGACY_ROLES = [
        'comms_social_runtime',
        'comms_social_worker',
        'comms_social_maintenance',
        'comms_social_migrator',
        'comms_social_owner',
    ];

    /** @var list<string> */
    public const array NEW_CELL_PREFIXES = ['messenger', 'feed'];

    /** @var list<string> */
    public const array LEGACY_REDIS_QUEUES = [
        'comms:comms-messages',
        'comms:comms-omnichannel',
        'comms:comms-realtime-intents',
        'comms:webhooks-dispatch',
        'comms:comms-webhooks-outbound',
        'comms:notifications-dispatch',
        'comms:social-feed-fanout',
        'comms:audit-merkle-seal',
        'comms:erasure-152fz',
        'comms:tenant-outbox-relay',
    ];

    public function __construct(
        private PostgresRoleProvisioner $roleProvisioner = new PostgresRoleProvisioner(),
        private GrantsApplier $grantsApplier = new GrantsApplier(),
        private RoleMatrixVerifier $matrixVerifier = new RoleMatrixVerifier(),
    ) {}

    /**
     * Phase 1 (Expand): provision the 10 new `messenger_*` and `feed_*` cluster roles
     * alongside legacy `comms_social_*` roles and enable dual-issuer mapping.
     *
     * @param  array<string, string>  $loginPasswords
     * @return array{roles_provisioned: int, cell_roles: int, utility_roles: int, password_encryption: string}
     */
    public function phase1Expand(PDO $dbaPdo, #[\SensitiveParameter] array $loginPasswords): array
    {
        return $this->roleProvisioner->provision($dbaPdo, $loginPasswords);
    }

    /**
     * Phase 2 (Migrate Data & Schemas): per-account atomic cutover inside a single transaction
     * with `SET LOCAL lock_timeout = '2s'`, schema/table moves, partition ownership transfer to
     * `feed_maintenance`, ACL grant application, and full 5x16 matrix verification.
     *
     * @return array{database: string, acl_sha256: string, matrix_violations: int, matrix_passed: bool}
     */
    public function phase2MigrateAccountDatabase(PDO $dbaPdo, string $databaseName): array
    {
        PostgresRoleProvisioner::assertDbaSession($dbaPdo);
        if ($dbaPdo->inTransaction()) {
            throw new RuntimeException('Phase 2 cutover must begin outside an active transaction.');
        }

        $qDb = ClusterRoleCatalog::quoteIdent($databaseName);
        $dbaPdo->beginTransaction();
        try {
            $dbaPdo->exec("SET LOCAL lock_timeout = '2s'; SET LOCAL statement_timeout = '30s'");

            $hasLegacyErasureJobs = $this->relationExists($dbaPdo, 'comms.msg_erasure_jobs');
            $activeLeases = 0;
            if ($hasLegacyErasureJobs) {
                $activeLeases = (int) ($dbaPdo->query(
                    'SELECT count(*) FROM comms.msg_erasure_jobs WHERE lease_until > pg_catalog.now()'
                )->fetchColumn() ?: 0);
            }
            if ($activeLeases > 0) {
                throw new RuntimeException("Cannot run Phase 2 cutover on {$databaseName}: {$activeLeases} active erasure lease(s) remain.");
            }

            foreach ($this->buildPhase2SqlStatements() as $sql) {
                $dbaPdo->exec($sql);
            }

            $dbaPdo->commit();
        } catch (Throwable $failure) {
            if ($dbaPdo->inTransaction()) {
                $dbaPdo->rollBack();
            }
            throw $failure;
        }

        // GrantsApplier manages its own transaction and snapshots catalog state post-commit.
        $acl = $this->grantsApplier->apply($dbaPdo, 'account');
        // Phase 2 runs while legacy comms_social_* roles still exist cluster-wide for Phase 3 drain;
        // enforce new-role 5x16 isolation here and reject remaining legacy roles only after Phase 4.
        $matrix = $this->matrixVerifier->verify($dbaPdo, 'account', allowLegacyRoles: true);
        if (!$matrix['passed']) {
            throw new RuntimeException(sprintf(
                'Phase 2 RoleMatrixVerifier failed for %s with %d violation(s).',
                $qDb,
                $matrix['violations'],
            ));
        }

        return [
            'database' => $acl['database'],
            'acl_sha256' => $acl['acl_sha256'],
            'matrix_violations' => $matrix['violations'],
            'matrix_passed' => $matrix['passed'],
        ];
    }

    /**
     * Phase 3 (Rolling Cutover Drain Gate): verify BOTH `integration.deliveries` (`consumer_name = 'comms'`)
     * AND legacy `comms:*` Redis queues have drained to zero before retiring legacy roles.
     *
     * @param  object|callable(list<string>): array<string, int|numeric-string>  $redis
     */
    public function phase3VerifyDrain(PDO $pdo, object|callable $redis): void
    {
        if ($this->relationExists($pdo, 'integration.deliveries')) {
            $remaining = (int) $pdo->query(<<<'SQL'
                SELECT count(*)
                  FROM integration.deliveries
                 WHERE consumer_name = 'comms'
                   AND state NOT IN ('acked', 'dead_letter')
                SQL)->fetchColumn();

            if ($remaining > 0) {
                throw new RuntimeException("Legacy 'comms' outbox deliveries not yet drained: {$remaining} remaining.");
            }
        }

        $nonEmptyQueues = $this->nonEmptyLegacyRedisQueues($redis);
        if ($nonEmptyQueues !== []) {
            throw new RuntimeException('Legacy comms:* Redis queues not yet drained: '.implode(', ', $nonEmptyQueues).'.');
        }
    }

    /**
     * Phase 4 (Contract): revoke CONNECT from `comms_social_*` on target database, drop legacy roles
     * once no dependent objects remain in `pg_shdepend`, and enforce zero remaining `comms_social_*` roles.
     *
     * @param  (object|callable(list<string>): array<string, int|numeric-string>)|null  $redis
     */
    public function phase4Contract(PDO $dbaPdo, string $databaseName, object|callable|null $redis = null): void
    {
        PostgresRoleProvisioner::assertDbaSession($dbaPdo);
        if ($dbaPdo->inTransaction()) {
            throw new RuntimeException('Phase 4 contract cleanup must run outside an active transaction.');
        }

        if ($redis !== null) {
            $this->phase3VerifyDrain($dbaPdo, $redis);
        }

        $currentDatabase = $dbaPdo->query('SELECT pg_catalog.current_database()')->fetchColumn();
        $onTargetDb = is_string($currentDatabase) && $currentDatabase === $databaseName;
        $qDb = ClusterRoleCatalog::quoteIdent($databaseName);

        foreach (self::LEGACY_ROLES as $role) {
            $stmt = $dbaPdo->prepare('SELECT 1 FROM pg_catalog.pg_roles WHERE rolname = ?');
            $stmt->execute([$role]);
            if ($stmt->fetchColumn() === false) {
                continue;
            }
            $qRole = ClusterRoleCatalog::quoteIdent($role);
            $dbaPdo->exec("REVOKE ALL ON DATABASE {$qDb} FROM {$qRole}");
            if ($onTargetDb) {
                $dbaPdo->exec("DROP OWNED BY {$qRole}");
            }

            $depStmt = $dbaPdo->prepare(<<<'SQL'
                SELECT count(*)
                  FROM pg_catalog.pg_shdepend d
                  JOIN pg_catalog.pg_roles r ON r.oid = d.refobjid
                 WHERE d.refclassid = 'pg_catalog.pg_authid'::regclass
                   AND r.rolname = ?
                SQL);
            $depStmt->execute([$role]);
            $deps = (int) $depStmt->fetchColumn();
            if ($deps > 0) {
                throw new RuntimeException("Cannot drop legacy role {$role}: {$deps} shared dependencies remain.");
            }
            $dbaPdo->exec("DROP ROLE IF EXISTS {$qRole}");
        }

        $remainingLegacy = $dbaPdo->query(
            "SELECT rolname FROM pg_catalog.pg_roles WHERE rolname LIKE 'comms\\_social\\_%' ORDER BY rolname COLLATE \"C\""
        )->fetchAll(PDO::FETCH_COLUMN);
        if ($remainingLegacy !== []) {
            throw new RuntimeException(
                'Phase 4 failed: legacy comms_social_* roles still exist: '.implode(', ', array_map('strval', $remainingLegacy)),
            );
        }

        if ($onTargetDb) {
            $matrix = $this->matrixVerifier->verify($dbaPdo, 'account', allowLegacyRoles: false);
            if (!$matrix['passed']) {
                throw new RuntimeException(sprintf(
                    'Phase 4 RoleMatrixVerifier failed for %s with %d violation(s).',
                    $qDb,
                    $matrix['violations'],
                ));
            }
        }
    }

    /**
     * Returns deterministic ordered DDL statements executed in Phase 2 inside `acc_<hex>`.
     *
     * @return list<string>
     */
    public function buildPhase2SqlStatements(): array
    {
        return [
            'CREATE SCHEMA IF NOT EXISTS notifications AUTHORIZATION messenger_owner',
            <<<'SQL'
            DO $$
            DECLARE
                v_tbl text;
                v_legacy_role text;
                v_part record;
                v_pol record;
                v_cell_prefix text;
                v_roles_sql text;
                v_alter_sql text;
                v_qual_expr text;
                v_check_expr text;
            BEGIN
                FOREACH v_tbl IN ARRAY ARRAY['ntf_notifications', 'ntf_preferences', 'ntf_realtime_delivery_intents'] LOOP
                    IF pg_catalog.to_regclass('audit.' || v_tbl) IS NOT NULL THEN
                        EXECUTE format('ALTER TABLE audit.%I SET SCHEMA notifications', v_tbl);
                    END IF;
                END LOOP;

                IF pg_catalog.to_regclass('comms.msg_erasure_jobs') IS NOT NULL THEN
                    ALTER TABLE comms.msg_erasure_jobs SET SCHEMA audit;
                    ALTER TABLE audit.msg_erasure_jobs RENAME TO sys_erasure_jobs;
                END IF;
                IF pg_catalog.to_regclass('comms.msg_erasure_receipts') IS NOT NULL THEN
                    ALTER TABLE comms.msg_erasure_receipts SET SCHEMA audit;
                    ALTER TABLE audit.msg_erasure_receipts RENAME TO sys_erasure_receipts;
                END IF;

                FOREACH v_tbl IN ARRAY ARRAY['webhook_subscriptions', 'webhook_deliveries', 'webhook_dlq'] LOOP
                    IF pg_catalog.to_regclass('comms.' || v_tbl) IS NOT NULL THEN
                        EXECUTE format('ALTER TABLE comms.%I SET SCHEMA audit', v_tbl);
                    END IF;
                END LOOP;

                IF EXISTS (SELECT 1 FROM pg_catalog.pg_namespace WHERE nspname = 'comms')
                   AND NOT EXISTS (SELECT 1 FROM pg_catalog.pg_namespace WHERE nspname = 'messenger') THEN
                    ALTER SCHEMA comms RENAME TO messenger;
                END IF;
                IF EXISTS (SELECT 1 FROM pg_catalog.pg_namespace WHERE nspname = 'social')
                   AND NOT EXISTS (SELECT 1 FROM pg_catalog.pg_namespace WHERE nspname = 'feed') THEN
                    ALTER SCHEMA social RENAME TO feed;
                END IF;

                -- Reassign objects owned by any legacy comms_social_* role before per-cell ownership assignment.
                FOREACH v_legacy_role IN ARRAY ARRAY[
                    'comms_social_owner',
                    'comms_social_migrator',
                    'comms_social_maintenance',
                    'comms_social_runtime',
                    'comms_social_worker'
                ] LOOP
                    IF EXISTS (SELECT 1 FROM pg_catalog.pg_roles WHERE rolname = v_legacy_role) THEN
                        EXECUTE format('REASSIGN OWNED BY %I TO feed_owner', v_legacy_role);
                    END IF;
                END LOOP;

                IF EXISTS (SELECT 1 FROM pg_catalog.pg_namespace WHERE nspname = 'messenger') THEN
                    ALTER SCHEMA messenger OWNER TO messenger_owner;
                    FOR v_part IN
                        SELECT c.relname
                          FROM pg_catalog.pg_class c
                          JOIN pg_catalog.pg_namespace n ON n.oid = c.relnamespace
                         WHERE n.nspname = 'messenger' AND c.relkind IN ('r', 'p', 'S', 'v')
                    LOOP
                        EXECUTE format('ALTER TABLE messenger.%I OWNER TO messenger_owner', v_part.relname);
                    END LOOP;
                END IF;

                IF EXISTS (SELECT 1 FROM pg_catalog.pg_namespace WHERE nspname = 'notifications') THEN
                    ALTER SCHEMA notifications OWNER TO messenger_owner;
                    FOR v_part IN
                        SELECT c.relname
                          FROM pg_catalog.pg_class c
                          JOIN pg_catalog.pg_namespace n ON n.oid = c.relnamespace
                         WHERE n.nspname = 'notifications' AND c.relkind IN ('r', 'p', 'S', 'v')
                    LOOP
                        EXECUTE format('ALTER TABLE notifications.%I OWNER TO messenger_owner', v_part.relname);
                    END LOOP;
                END IF;

                FOREACH v_tbl IN ARRAY ARRAY['feed', 'audit', 'integration'] LOOP
                    IF EXISTS (SELECT 1 FROM pg_catalog.pg_namespace WHERE nspname = v_tbl) THEN
                        EXECUTE format('ALTER SCHEMA %I OWNER TO feed_owner', v_tbl);
                        FOR v_part IN
                            SELECT c.relname
                              FROM pg_catalog.pg_class c
                              JOIN pg_catalog.pg_namespace n ON n.oid = c.relnamespace
                             WHERE n.nspname = v_tbl AND c.relkind IN ('r', 'p', 'S', 'v')
                        LOOP
                            EXECUTE format('ALTER TABLE %I.%I OWNER TO feed_owner', v_tbl, v_part.relname);
                        END LOOP;
                    END IF;
                END LOOP;

                -- Transfer all child partitions of audit.sys_audit_log and integration.* to feed_maintenance (S09/ADR-N34).
                FOR v_part IN
                    SELECT n.nspname AS schema_name, c.relname AS part_name
                      FROM pg_catalog.pg_inherits i
                      JOIN pg_catalog.pg_class parent ON parent.oid = i.inhparent
                      JOIN pg_catalog.pg_namespace pn ON pn.oid = parent.relnamespace
                      JOIN pg_catalog.pg_class c ON c.oid = i.inhrelid
                      JOIN pg_catalog.pg_namespace n ON n.oid = c.relnamespace
                     WHERE (pn.nspname = 'audit' AND parent.relname = 'sys_audit_log')
                        OR (pn.nspname = 'integration' AND parent.relname IN ('events', 'deliveries'))
                LOOP
                    EXECUTE format('ALTER TABLE %I.%I OWNER TO feed_maintenance', v_part.schema_name, v_part.part_name);
                END LOOP;

                -- Migrate RLS policy grantees and role-specific predicates on moved/renamed tables
                -- from comms_social_* to the replacement messenger_* / feed_* roles so Phase 4 can drop legacy roles.
                FOR v_pol IN
                    SELECT n.nspname AS schema_name,
                           c.relname AS table_name,
                           p.polname AS policy_name,
                           p.polroles AS role_oids,
                           pg_catalog.pg_get_expr(p.polqual, p.polrelid) AS qual_expr,
                           pg_catalog.pg_get_expr(p.polwithcheck, p.polrelid) AS check_expr
                      FROM pg_catalog.pg_policy p
                      JOIN pg_catalog.pg_class c ON c.oid = p.polrelid
                      JOIN pg_catalog.pg_namespace n ON n.oid = c.relnamespace
                     WHERE n.nspname !~ '^pg_'
                       AND n.nspname <> 'information_schema'
                       AND (
                           EXISTS (
                               SELECT 1
                                 FROM pg_catalog.pg_roles r
                                WHERE r.oid = ANY(p.polroles)
                                  AND r.rolname LIKE 'comms\_social\_%'
                           )
                           OR coalesce(pg_catalog.pg_get_expr(p.polqual, p.polrelid), '') LIKE '%comms\_social\_%'
                           OR coalesce(pg_catalog.pg_get_expr(p.polwithcheck, p.polrelid), '') LIKE '%comms\_social\_%'
                       )
                LOOP
                    v_cell_prefix := CASE
                        WHEN v_pol.schema_name IN ('messenger', 'notifications') THEN 'messenger'
                        ELSE 'feed'
                    END;
                    v_alter_sql := format('ALTER POLICY %I ON %I.%I', v_pol.policy_name, v_pol.schema_name, v_pol.table_name);

                    IF 0::oid = ANY(v_pol.role_oids) THEN
                        v_roles_sql := 'PUBLIC';
                    ELSE
                        SELECT pg_catalog.string_agg(DISTINCT pg_catalog.quote_ident(mapped_role), ', ' ORDER BY pg_catalog.quote_ident(mapped_role))
                          INTO v_roles_sql
                          FROM (
                              SELECT CASE r.rolname
                                         WHEN 'comms_social_runtime' THEN v_cell_prefix || '_runtime'
                                         WHEN 'comms_social_worker' THEN v_cell_prefix || '_worker'
                                         WHEN 'comms_social_maintenance' THEN v_cell_prefix || '_maintenance'
                                         WHEN 'comms_social_migrator' THEN v_cell_prefix || '_migrator'
                                         WHEN 'comms_social_owner' THEN v_cell_prefix || '_owner'
                                         ELSE r.rolname
                                     END AS mapped_role
                                FROM pg_catalog.unnest(v_pol.role_oids) AS role_oid
                                JOIN pg_catalog.pg_roles r ON r.oid = role_oid
                          ) mapped;
                    END IF;

                    IF v_roles_sql IS NOT NULL AND v_roles_sql <> '' THEN
                        v_alter_sql := v_alter_sql || ' TO ' || v_roles_sql;
                    END IF;

                    IF v_pol.qual_expr IS NOT NULL THEN
                        v_qual_expr := v_pol.qual_expr;
                        v_qual_expr := pg_catalog.replace(v_qual_expr, 'comms_social_runtime', v_cell_prefix || '_runtime');
                        v_qual_expr := pg_catalog.replace(v_qual_expr, 'comms_social_worker', v_cell_prefix || '_worker');
                        v_qual_expr := pg_catalog.replace(v_qual_expr, 'comms_social_maintenance', v_cell_prefix || '_maintenance');
                        v_qual_expr := pg_catalog.replace(v_qual_expr, 'comms_social_migrator', v_cell_prefix || '_migrator');
                        v_qual_expr := pg_catalog.replace(v_qual_expr, 'comms_social_owner', v_cell_prefix || '_owner');
                        v_alter_sql := v_alter_sql || ' USING (' || v_qual_expr || ')';
                    END IF;

                    IF v_pol.check_expr IS NOT NULL THEN
                        v_check_expr := v_pol.check_expr;
                        v_check_expr := pg_catalog.replace(v_check_expr, 'comms_social_runtime', v_cell_prefix || '_runtime');
                        v_check_expr := pg_catalog.replace(v_check_expr, 'comms_social_worker', v_cell_prefix || '_worker');
                        v_check_expr := pg_catalog.replace(v_check_expr, 'comms_social_maintenance', v_cell_prefix || '_maintenance');
                        v_check_expr := pg_catalog.replace(v_check_expr, 'comms_social_migrator', v_cell_prefix || '_migrator');
                        v_check_expr := pg_catalog.replace(v_check_expr, 'comms_social_owner', v_cell_prefix || '_owner');
                        v_alter_sql := v_alter_sql || ' WITH CHECK (' || v_check_expr || ')';
                    END IF;

                    EXECUTE v_alter_sql;
                END LOOP;

                -- Clear remaining legacy role ACL/default-ACL references in this database after object/policy migration.
                FOREACH v_legacy_role IN ARRAY ARRAY[
                    'comms_social_owner',
                    'comms_social_migrator',
                    'comms_social_maintenance',
                    'comms_social_runtime',
                    'comms_social_worker'
                ] LOOP
                    IF EXISTS (SELECT 1 FROM pg_catalog.pg_roles WHERE rolname = v_legacy_role) THEN
                        EXECUTE format('DROP OWNED BY %I', v_legacy_role);
                    END IF;
                END LOOP;
            END $$;
            SQL,
        ];
    }

    private function relationExists(PDO $pdo, string $qualifiedName): bool
    {
        $stmt = $pdo->prepare('SELECT pg_catalog.to_regclass(?) IS NOT NULL');
        $stmt->execute([$qualifiedName]);

        return in_array($stmt->fetchColumn(), [true, 't', 1, '1'], true);
    }

    /**
     * @param  object|callable(list<string>): array<string, int|numeric-string>  $redis
     * @return list<string>
     */
    private function nonEmptyLegacyRedisQueues(object|callable $redis): array
    {
        if (is_callable($redis)) {
            $depths = $redis(self::LEGACY_REDIS_QUEUES);
            if (!is_array($depths)) {
                throw new RuntimeException('Legacy Redis queue inspector callable must return an array.');
            }
            $nonEmpty = [];
            foreach ($depths as $queue => $depth) {
                if ((int) $depth > 0) {
                    $nonEmpty[] = "{$queue}=".(int) $depth;
                }
            }

            return $nonEmpty;
        }

        if (method_exists($redis, 'client')) {
            $client = $redis->client();
            if (is_object($client)) {
                $redis = $client;
            }
        }

        if (!method_exists($redis, 'lLen') || !method_exists($redis, 'zCard')) {
            throw new InvalidArgumentException('phase3VerifyDrain requires a Redis client with lLen/zCard or a queue-depth callable.');
        }

        $nonEmpty = [];
        $seenKeys = [];
        foreach (self::LEGACY_REDIS_QUEUES as $queue) {
            foreach (["queues:{$queue}", "comms_queues:{$queue}", $queue] as $listKey) {
                $seenKeys[$listKey] = true;
                $depth = $this->redisKeyDepth($redis, $listKey, 'list');
                if ($depth > 0) {
                    $nonEmpty[] = "{$listKey}={$depth}";
                }
            }
            foreach (['delayed', 'reserved'] as $suffix) {
                foreach (["queues:{$queue}:{$suffix}", "comms_queues:{$queue}:{$suffix}", "{$queue}:{$suffix}"] as $zKey) {
                    $seenKeys[$zKey] = true;
                    $depth = $this->redisKeyDepth($redis, $zKey, 'zset');
                    if ($depth > 0) {
                        $nonEmpty[] = "{$zKey}={$depth}";
                    }
                }
            }
        }

        if (method_exists($redis, 'scan')) {
            $cursor = null;
            do {
                /** @var list<string>|false $batch */
                $batch = $redis->scan($cursor, '*comms:*', 200);
                if (is_array($batch)) {
                    foreach ($batch as $key) {
                        $keyStr = (string) $key;
                        if (isset($seenKeys[$keyStr])) {
                            continue;
                        }
                        $seenKeys[$keyStr] = true;
                        $depth = $this->redisKeyDepth($redis, $keyStr, null);
                        if ($depth > 0) {
                            $nonEmpty[] = "{$keyStr}={$depth}";
                        }
                    }
                }
            } while ($cursor !== null && $cursor !== 0 && $batch !== false);
        }

        return $nonEmpty;
    }

    private function redisKeyDepth(object $redis, string $key, ?string $expectedKind): int
    {
        if (method_exists($redis, 'type')) {
            $type = $redis->type($key);
            // ext-redis constants: 0=NOT_FOUND, 1=STRING, 2=SET, 3=LIST, 4=ZSET, 5=HASH, 6=STREAM.
            if ($type === 0 || $type === false || $type === 'none') {
                return 0;
            }
            if ($type === 3 || $type === 'list') {
                return (int) $redis->lLen($key);
            }
            if ($type === 4 || $type === 'zset') {
                return (int) $redis->zCard($key);
            }
            if (($type === 2 || $type === 'set') && method_exists($redis, 'sCard')) {
                return (int) $redis->sCard($key);
            }
            if (($type === 6 || $type === 'stream') && method_exists($redis, 'xLen')) {
                return (int) $redis->xLen($key);
            }

            return 1;
        }

        return $expectedKind === 'zset' ? (int) $redis->zCard($key) : (int) $redis->lLen($key);
    }
}
