<?php

declare(strict_types=1);

namespace FlexCrm\DbVerify\Tests;

use FlexCrm\DbVerify\CatalogVerifier;
use FlexCrm\DbVerify\GrantsApplier;
use FlexCrm\DbVerify\RoleMatrixVerifier;
use FlexCrm\Modules\Provisioning\Domain\ClusterRoleCatalog;
use FlexCrm\Modules\Provisioning\Infrastructure\Migrations\MessengerFeedCutoverRunner;
use PDO;
use PDOStatement;
use PHPUnit\Framework\TestCase;
use RuntimeException;

require_once __DIR__.'/../../../modules/central/Provisioning/src/Domain/ClusterRoleCatalog.php';
require_once __DIR__.'/../../../modules/central/Provisioning/src/Infrastructure/Postgres/PostgresRoleProvisioner.php';
require_once __DIR__.'/../../db-verify/src/GrantsApplier.php';
require_once __DIR__.'/../../db-verify/src/CatalogVerifier.php';
require_once __DIR__.'/../../db-verify/src/RoleMatrixVerifier.php';
require_once __DIR__.'/../../../modules/central/Provisioning/src/Infrastructure/Migrations/MessengerFeedCutoverRunner.php';

final class RoleMatrix33IsolationTest extends TestCase
{
    public function testClusterRoleCatalogProduces33RolesWithoutLegacyCommsSocial(): void
    {
        $roles = ClusterRoleCatalog::roleDefinitions();
        $allNames = ClusterRoleCatalog::allRoles();

        self::assertCount(33, $roles);
        self::assertCount(33, $allNames);
        self::assertCount(33, array_unique($allNames));
        self::assertCount(26, ClusterRoleCatalog::loginRoleNames());
        self::assertCount(6, ClusterRoleCatalog::CELL_PREFIXES);
        self::assertCount(5, ClusterRoleCatalog::TENANT_ROLE_PREFIXES);

        foreach ($allNames as $name) {
            self::assertStringNotContainsString('comms_social', $name);
        }

        self::assertSame('messenger', ClusterRoleCatalog::TENANT_SCHEMA_OWNERS['messenger']);
        self::assertSame('messenger', ClusterRoleCatalog::TENANT_SCHEMA_OWNERS['notifications']);
        self::assertSame('feed', ClusterRoleCatalog::TENANT_SCHEMA_OWNERS['feed']);
        self::assertSame('feed', ClusterRoleCatalog::TENANT_SCHEMA_OWNERS['audit']);
        self::assertSame('feed', ClusterRoleCatalog::TENANT_SCHEMA_OWNERS['integration']);
        self::assertSame('cp', ClusterRoleCatalog::CONTROL_SCHEMA_OWNERS['cp_integration']);
        self::assertArrayNotHasKey('integration', ClusterRoleCatalog::CONTROL_SCHEMA_OWNERS);
        self::assertArrayHasKey('notifications.can_subscribe_realtime_scope_v1(text,uuid)', ClusterRoleCatalog::DEFINER_POLICIES);
    }

    public function testGrantsApplierDeclarationCovers33RolesAnd5x16Matrix(): void
    {
        $applier = new GrantsApplier();
        $decl = $applier->declaration();

        self::assertCount(30, $decl['trusted_cell_roles']);
        self::assertCount(12, $decl['runtime_worker_roles']);
        self::assertArrayHasKey('messenger', GrantsApplier::CROSS_CELL_SCHEMA_USAGE);
        self::assertArrayHasKey('feed', GrantsApplier::CROSS_CELL_SCHEMA_USAGE);
        self::assertArrayNotHasKey('comms_social', GrantsApplier::CROSS_CELL_SCHEMA_USAGE);

        $allMatrixSchemas = array_merge(...array_values(GrantsApplier::MATRIX_CELL_OWNED_SCHEMAS));
        self::assertCount(5, GrantsApplier::MATRIX_CELL_OWNED_SCHEMAS);
        self::assertCount(16, $allMatrixSchemas);

        $restrictedTables = array_column($decl['restricted_tables'], 'table');
        self::assertContains('messenger.msg_realtime_publish_intents', $restrictedTables);
        self::assertContains('messenger.msg_omnichannel_delivery_log', $restrictedTables);
        self::assertContains('notifications.ntf_realtime_delivery_intents', $restrictedTables);

        $catalogSource = (string) file_get_contents(__DIR__.'/../../db-verify/src/CatalogVerifier.php');
        self::assertStringNotContainsString('comms_social_runtime', $catalogSource);
    }

    public function testRoleMatrixVerifierEnforces5x16IsolationAndRejectsCrossCellLeakOrLegacyRole(): void
    {
        $verifier = new RoleMatrixVerifier(new GrantsApplier());

        // 1. Clean 5x16 matrix (10 runtime/worker roles x 16 schemas) passes with 0 violations.
        $cleanPdo = $this->createFakeAccountPdo(legacyRoles: [], leakedPair: null);
        $passResult = $verifier->verify($cleanPdo, 'account');
        self::assertTrue($passResult['passed']);
        self::assertSame(0, $passResult['violations']);

        $checkedCrossCellOps = array_column($passResult['rows'], 'operation');
        self::assertContains('cross_cell_dml:feed.sck_posts', $checkedCrossCellOps);
        self::assertContains('cross_cell_dml:feed.feed_post_meta', $checkedCrossCellOps);
        self::assertContains('cross_cell_dml:audit.sys_erasure_jobs', $checkedCrossCellOps);
        self::assertContains('cross_cell_dml:messenger.msg_entity_channels', $checkedCrossCellOps);

        // 2. Cross-cell privilege leak on first or second table in a schema fails closed.
        foreach ([
            ['messenger_runtime', 'feed.sck_posts'],
            ['messenger_runtime', 'feed.feed_post_meta'],
            ['messenger_worker', 'audit.sys_erasure_jobs'],
        ] as $leakedPair) {
            $leakPdo = $this->createFakeAccountPdo(legacyRoles: [], leakedPair: $leakedPair);
            $leakResult = $verifier->verify($leakPdo, 'account');
            self::assertFalse($leakResult['passed'], "Expected leak detection for {$leakedPair[0]} -> {$leakedPair[1]}");
            self::assertGreaterThan(0, $leakResult['violations']);
        }

        // 3. By default (post-Phase 4), any legacy comms_social_* role fails closed.
        $legacyPdo = $this->createFakeAccountPdo(legacyRoles: ['comms_social_runtime'], leakedPair: null);
        $legacyResult = $verifier->verify($legacyPdo, 'account');
        self::assertFalse($legacyResult['passed']);
        self::assertGreaterThan(0, $legacyResult['violations']);

        // 4. Phase 2 mode permits remaining comms_social_* roles while still failing on a second-table leak.
        $phase2Ok = $verifier->verify($legacyPdo, 'account', allowLegacyRoles: true);
        self::assertTrue($phase2Ok['passed']);
        self::assertSame(0, $phase2Ok['violations']);

        $phase2LeakPdo = $this->createFakeAccountPdo(
            legacyRoles: ['comms_social_runtime'],
            leakedPair: ['messenger_runtime', 'feed.feed_post_meta'],
        );
        $phase2Leak = $verifier->verify($phase2LeakPdo, 'account', allowLegacyRoles: true);
        self::assertFalse($phase2Leak['passed']);
        self::assertGreaterThan(0, $phase2Leak['violations']);
    }

    public function testCutoverRunnerPhase2SqlCoversAllSchemaMovesRlsMigrationAndPartitionOwnership(): void
    {
        $runner = new MessengerFeedCutoverRunner();
        $sql = implode("\n", $runner->buildPhase2SqlStatements());

        self::assertStringContainsString('CREATE SCHEMA IF NOT EXISTS notifications AUTHORIZATION messenger_owner', $sql);
        self::assertStringContainsString('ALTER SCHEMA comms RENAME TO messenger', $sql);
        self::assertStringContainsString('ALTER SCHEMA social RENAME TO feed', $sql);
        self::assertStringContainsString('ALTER TABLE audit.msg_erasure_jobs RENAME TO sys_erasure_jobs', $sql);
        self::assertStringContainsString('ALTER TABLE audit.msg_erasure_receipts RENAME TO sys_erasure_receipts', $sql);
        self::assertStringContainsString('OWNER TO feed_maintenance', $sql);
        self::assertStringContainsString('pg_catalog.pg_policy', $sql);
        self::assertStringContainsString('ALTER POLICY %I ON %I.%I', $sql);
        self::assertStringContainsString('comms_social_runtime', $sql);
        self::assertStringContainsString('comms_social_worker', $sql);
        self::assertStringContainsString('DROP OWNED BY %I', $sql);
    }

    public function testCutoverRunnerPhase2RetryChecksRegclassSeparatelyAndPhase3AndPhase4EnforceDrainAndRetirement(): void
    {
        $runner = new MessengerFeedCutoverRunner();

        // Phase 2 retry: to_regclass('comms.msg_erasure_jobs') returns false -> never queries comms.msg_erasure_jobs.
        $executedSql = [];
        $phase2RetryPdo = $this->createCutoverFakePdo(
            executedSql: $executedSql,
            hasLegacyErasureTable: false,
            hasDeliveriesTable: false,
            openCommsDeliveries: 0,
            remainingLegacyRolesAfterDrop: ['comms_social_runtime'],
        );
        $phase2Result = $runner->phase2MigrateAccountDatabase($phase2RetryPdo, 'acc_0123456789abcdef0123456789abcdef');
        self::assertTrue($phase2Result['matrix_passed']);
        self::assertNotContains('SELECT count(*) FROM comms.msg_erasure_jobs WHERE lease_until > pg_catalog.now()', $executedSql);

        // Phase 3: fails if integration.deliveries has open 'comms' deliveries (even when Redis is drained).
        $dirtyOutboxPdo = $this->createCutoverFakePdo(
            executedSql: $executedSql,
            hasLegacyErasureTable: false,
            hasDeliveriesTable: true,
            openCommsDeliveries: 2,
            remainingLegacyRolesAfterDrop: [],
        );
        try {
            $runner->phase3VerifyDrain($dirtyOutboxPdo, static fn (array $queues): array => array_fill_keys($queues, 0));
            self::fail('Expected phase3VerifyDrain to fail on open comms deliveries.');
        } catch (RuntimeException $error) {
            self::assertStringContainsString('outbox deliveries', $error->getMessage());
        }

        // Phase 3: fails if legacy comms:* Redis queues are non-empty (even when integration.deliveries is absent/empty).
        $cleanOutboxPdo = $this->createCutoverFakePdo(
            executedSql: $executedSql,
            hasLegacyErasureTable: false,
            hasDeliveriesTable: false,
            openCommsDeliveries: 0,
            remainingLegacyRolesAfterDrop: [],
        );
        try {
            $runner->phase3VerifyDrain($cleanOutboxPdo, static fn (array $queues): array => ['comms:comms-messages' => 3]);
            self::fail('Expected phase3VerifyDrain to fail on non-empty comms:* Redis queues.');
        } catch (RuntimeException $error) {
            self::assertStringContainsString('Redis queues', $error->getMessage());
        }

        // Phase 3 passes only when both integration.deliveries and comms:* Redis queues are zero.
        $runner->phase3VerifyDrain($cleanOutboxPdo, static fn (array $queues): array => array_fill_keys($queues, 0));

        // Phase 3 object-based Redis inspection detects non-empty queues:comms:* keys too.
        $nonEmptyRedisObj = new class {
            public function type(string $key): int
            {
                return $key === 'queues:comms:comms-messages' ? 3 : 0;
            }

            public function lLen(string $key): int
            {
                return $key === 'queues:comms:comms-messages' ? 1 : 0;
            }

            public function zCard(string $key): int
            {
                return 0;
            }
        };
        try {
            $runner->phase3VerifyDrain($cleanOutboxPdo, $nonEmptyRedisObj);
            self::fail('Expected phase3VerifyDrain to fail on non-empty Redis object queue.');
        } catch (RuntimeException $error) {
            self::assertStringContainsString('queues:comms:comms-messages=1', $error->getMessage());
        }

        // Phase 4: fails if any legacy comms_social_* role remains in pg_roles after contract cleanup.
        try {
            $runner->phase4Contract($phase2RetryPdo, 'acc_0123456789abcdef0123456789abcdef');
            self::fail('Expected phase4Contract to reject remaining legacy comms_social_* roles.');
        } catch (RuntimeException $error) {
            self::assertStringContainsString('comms_social_*', $error->getMessage());
        }

        // Phase 4 passes when all comms_social_* roles are dropped and account matrix is clean.
        $runner->phase4Contract($cleanOutboxPdo, 'acc_0123456789abcdef0123456789abcdef');
        $this->addToAssertionCount(1);
    }

    /**
     * @param  list<string>  $legacyRoles
     * @param  array{0: string, 1: string}|null  $leakedPair
     */
    private function createFakeAccountPdo(array $legacyRoles, ?array $leakedPair): PDO
    {
        $schemaTables = [
            'org' => ['org.org_users'],
            'access' => ['access.acc_roles'],
            'crm' => ['crm.crm_deals'],
            'tasks' => ['tasks.tsk_tasks'],
            'office_ops' => ['office_ops.cal_events'],
            'commerce' => ['commerce.tcom_company_stores'],
            'vert_construction' => ['vert_construction.cns_objects'],
            'files' => ['files.v_nodes'],
            'messenger' => ['messenger.msg_entity_channels'],
            'notifications' => ['notifications.ntf_notifications'],
            'feed' => ['feed.sck_posts', 'feed.feed_post_meta'],
            'audit' => ['audit.sys_audit_log', 'audit.sys_erasure_jobs'],
            'ai' => ['ai.ai_pii_map'],
            'ai_agt' => ['ai_agt.agt_runs'],
            'ai_knk' => ['ai_knk.knk_documents'],
            'ai_pxm' => ['ai_pxm.pxm_routes'],
        ];

        $pdo = $this->createStub(PDO::class);
        $pdo->method('query')->willReturnCallback(function (string $sql) use ($legacyRoles): PDOStatement {
            $stmt = $this->createStub(PDOStatement::class);
            if (str_contains($sql, 'pg_catalog.pg_database')) {
                $stmt->method('fetch')->willReturn(['datname' => 'acc_test', 'datistemplate' => false, 'datallowconn' => true]);
            } elseif (str_contains($sql, 'comms\\_social\\_%')) {
                $stmt->method('fetchAll')->willReturn($legacyRoles);
            } else {
                $stmt->method('fetchAll')->willReturn([]);
                $stmt->method('fetchColumn')->willReturn(false);
            }

            return $stmt;
        });

        $pdo->method('prepare')->willReturnCallback(function (string $sql) use ($schemaTables, $leakedPair): PDOStatement {
            $stmt = new class($sql, $schemaTables, $leakedPair) extends PDOStatement {
                /** @var list<mixed> */
                private array $params = [];

                /** @param array<string, list<string>> $schemaTables @param array{0: string, 1: string}|null $leakedPair */
                public function __construct(
                    private readonly string $sql,
                    private readonly array $schemaTables,
                    private readonly ?array $leakedPair,
                ) {}

                public function execute(?array $params = null): bool
                {
                    $this->params = $params ?? [];

                    return true;
                }

                public function fetchColumn(int $column = 0): mixed
                {
                    if (str_contains($this->sql, 'has_database_privilege')) {
                        return false;
                    }
                    if (str_contains($this->sql, 'has_schema_privilege')) {
                        return false;
                    }
                    if (str_contains($this->sql, 'has_table_privilege')) {
                        if ($this->leakedPair !== null && ($this->params[0] ?? null) === $this->leakedPair[0] && ($this->params[1] ?? null) === $this->leakedPair[1]) {
                            return true;
                        }

                        return false;
                    }
                    if (str_contains($this->sql, 'FROM pg_catalog.pg_class c')) {
                        // relationExists check for restricted_tables / tenant_binding: skip restricted_tables in stub.
                        return false;
                    }

                    return false;
                }

                /** @return list<mixed> */
                public function fetchAll(int $mode = PDO::FETCH_DEFAULT, mixed ...$args): array
                {
                    if (str_contains($this->sql, 'FROM pg_catalog.pg_class c')) {
                        $schema = (string) ($this->params[0] ?? '');

                        return $this->schemaTables[$schema] ?? [];
                    }

                    return [];
                }
            };

            return $stmt;
        });

        return $pdo;
    }

    /**
     * @param  list<string>  $executedSql
     * @param  list<string>  $remainingLegacyRolesAfterDrop
     */
    private function createCutoverFakePdo(
        array &$executedSql,
        bool $hasLegacyErasureTable,
        bool $hasDeliveriesTable,
        int $openCommsDeliveries,
        array $remainingLegacyRolesAfterDrop,
    ): PDO {
        $inTx = false;
        $schemaTables = [
            'org' => ['org.org_users'],
            'access' => ['access.acc_roles'],
            'crm' => ['crm.crm_deals'],
            'tasks' => ['tasks.tsk_tasks'],
            'office_ops' => ['office_ops.cal_events'],
            'commerce' => ['commerce.tcom_company_stores'],
            'vert_construction' => ['vert_construction.cns_objects'],
            'files' => ['files.v_nodes'],
            'messenger' => ['messenger.msg_entity_channels'],
            'notifications' => ['notifications.ntf_notifications'],
            'feed' => ['feed.sck_posts', 'feed.feed_post_meta'],
            'audit' => ['audit.sys_audit_log', 'audit.sys_erasure_jobs'],
            'ai' => ['ai.ai_pii_map'],
            'ai_agt' => ['ai_agt.agt_runs'],
            'ai_knk' => ['ai_knk.knk_documents'],
            'ai_pxm' => ['ai_pxm.pxm_routes'],
        ];

        $pdo = $this->createStub(PDO::class);
        $pdo->method('inTransaction')->willReturnCallback(static function () use (&$inTx): bool {
            return $inTx;
        });
        $pdo->method('beginTransaction')->willReturnCallback(static function () use (&$inTx): bool {
            $inTx = true;

            return true;
        });
        $pdo->method('commit')->willReturnCallback(static function () use (&$inTx): bool {
            $inTx = false;

            return true;
        });
        $pdo->method('rollBack')->willReturnCallback(static function () use (&$inTx): bool {
            $inTx = false;

            return true;
        });
        $pdo->method('exec')->willReturnCallback(static function (string $sql) use (&$executedSql): int {
            $executedSql[] = $sql;

            return 0;
        });
        $pdo->method('query')->willReturnCallback(function (string $sql) use (
            &$executedSql,
            $openCommsDeliveries,
            $remainingLegacyRolesAfterDrop,
        ): PDOStatement {
            $executedSql[] = $sql;
            $stmt = $this->createStub(PDOStatement::class);
            if (str_contains($sql, 'rolsuper')) {
                $stmt->method('fetch')->willReturn([
                    'server_version_num' => 190000,
                    'database_name' => 'acc_0123456789abcdef0123456789abcdef',
                    'session_user' => 'postgres',
                    'current_user' => 'postgres',
                    'rolsuper' => true,
                    'rolcreaterole' => true,
                ]);
            } elseif (str_contains($sql, 'pg_catalog.pg_database')) {
                $stmt->method('fetch')->willReturn([
                    'oid' => 1,
                    'datname' => 'acc_0123456789abcdef0123456789abcdef',
                    'datistemplate' => false,
                    'datallowconn' => true,
                ]);
            } elseif (str_contains($sql, 'pg_catalog.current_database()')) {
                $stmt->method('fetchColumn')->willReturn('acc_0123456789abcdef0123456789abcdef');
            } elseif (str_contains($sql, 'FROM integration.deliveries')) {
                $stmt->method('fetchColumn')->willReturn($openCommsDeliveries);
            } elseif (str_contains($sql, 'comms\\_social\\_%')) {
                $stmt->method('fetchAll')->willReturn($remainingLegacyRolesAfterDrop);
            } else {
                $stmt->method('fetchAll')->willReturn([]);
                $stmt->method('fetchColumn')->willReturn(false);
            }

            return $stmt;
        });

        $pdo->method('prepare')->willReturnCallback(function (string $sql) use (
            &$executedSql,
            $hasLegacyErasureTable,
            $hasDeliveriesTable,
            $schemaTables,
        ): PDOStatement {
            $stmt = new class($sql, $executedSql, $hasLegacyErasureTable, $hasDeliveriesTable, $schemaTables) extends PDOStatement {
                /** @var list<mixed> */
                private array $params = [];

                /** @var list<string> */
                private array $executedSqlRef;

                /** @param list<string> $executedSql @param array<string, list<string>> $schemaTables */
                public function __construct(
                    private readonly string $sql,
                    array &$executedSql,
                    private readonly bool $hasLegacyErasureTable,
                    private readonly bool $hasDeliveriesTable,
                    private readonly array $schemaTables,
                ) {
                    $this->executedSqlRef = &$executedSql;
                }

                public function execute(?array $params = null): bool
                {
                    $this->params = $params ?? [];
                    $this->executedSqlRef[] = $this->sql;

                    return true;
                }

                public function fetchColumn(int $column = 0): mixed
                {
                    if (str_contains($this->sql, 'pg_catalog.to_regclass(?)')) {
                        $rel = (string) ($this->params[0] ?? '');
                        if ($rel === 'comms.msg_erasure_jobs') {
                            return $this->hasLegacyErasureTable;
                        }
                        if ($rel === 'integration.deliveries') {
                            return $this->hasDeliveriesTable;
                        }

                        return false;
                    }
                    if (str_contains($this->sql, 'pg_catalog.pg_roles WHERE rolname = ?')) {
                        return false;
                    }

                    return false;
                }

                /** @return list<mixed> */
                public function fetchAll(int $mode = PDO::FETCH_DEFAULT, mixed ...$args): array
                {
                    if (str_contains($this->sql, 'FROM pg_catalog.pg_class c')) {
                        $schema = (string) ($this->params[0] ?? '');

                        return $this->schemaTables[$schema] ?? [];
                    }

                    return [];
                }
            };

            return $stmt;
        });

        return $pdo;
    }
}
