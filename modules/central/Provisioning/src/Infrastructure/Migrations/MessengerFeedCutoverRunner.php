<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Provisioning\Infrastructure\Migrations;

use FlexCrm\DbVerify\GrantsApplier;
use FlexCrm\DbVerify\RoleMatrixVerifier;
use FlexCrm\Modules\Provisioning\Domain\ClusterRoleCatalog;
use FlexCrm\Modules\Provisioning\Infrastructure\Postgres\PostgresRoleProvisioner;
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

            $activeLeases = (int) ($dbaPdo->query(<<<'SQL'
                SELECT CASE
                    WHEN pg_catalog.to_regclass('comms.msg_erasure_jobs') IS NOT NULL
                    THEN (SELECT count(*) FROM comms.msg_erasure_jobs WHERE lease_until > pg_catalog.now())
                    ELSE 0
                END
                SQL)->fetchColumn() ?: 0);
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
        $matrix = $this->matrixVerifier->verify($dbaPdo, 'account');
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
     * Phase 3 (Rolling Cutover Drain Gate): verify zero legacy `comms` deliveries remain open.
     */
    public function phase3VerifyDrain(PDO $pdo): void
    {
        if ($pdo->query("SELECT pg_catalog.to_regclass('integration.deliveries')")->fetchColumn() === null) {
            return;
        }

        $remaining = (int) $pdo->query(<<<'SQL'
            SELECT count(*)
              FROM integration.deliveries
             WHERE consumer_id = 'comms'
               AND state IN ('pending', 'leased', 'failed_retryable', 'uncertain')
            SQL)->fetchColumn();

        if ($remaining > 0) {
            throw new RuntimeException("Legacy 'comms' outbox deliveries not yet drained: {$remaining} remaining.");
        }
    }

    /**
     * Phase 4 (Contract): revoke CONNECT from `comms_social_*` on target database and drop legacy roles
     * once no dependent objects remain in `pg_shdepend`.
     */
    public function phase4Contract(PDO $dbaPdo, string $databaseName): void
    {
        PostgresRoleProvisioner::assertDbaSession($dbaPdo);
        if ($dbaPdo->inTransaction()) {
            throw new RuntimeException('Phase 4 contract cleanup must run outside an active transaction.');
        }

        $qDb = ClusterRoleCatalog::quoteIdent($databaseName);
        foreach (self::LEGACY_ROLES as $role) {
            $stmt = $dbaPdo->prepare('SELECT 1 FROM pg_catalog.pg_roles WHERE rolname = ?');
            $stmt->execute([$role]);
            if ($stmt->fetchColumn() === false) {
                continue;
            }
            $qRole = ClusterRoleCatalog::quoteIdent($role);
            $dbaPdo->exec("REVOKE ALL ON DATABASE {$qDb} FROM {$qRole}");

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
                v_part record;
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

                IF EXISTS (SELECT 1 FROM pg_catalog.pg_namespace WHERE nspname = 'messenger') THEN
                    ALTER SCHEMA messenger OWNER TO messenger_owner;
                    REASSIGN OWNED BY comms_social_owner TO feed_owner;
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
            END $$;
            SQL,
        ];
    }
}
