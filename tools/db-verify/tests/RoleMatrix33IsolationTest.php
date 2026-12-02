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

        $verifierSource = (string) file_get_contents(__DIR__.'/../../db-verify/src/RoleMatrixVerifier.php');
        self::assertStringNotContainsString('LIMIT 1', $verifierSource);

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
        self::assertContains('cross_cell_dml:messenger.msg_entity_channels', $checkedCrossCellOps);

        // 2. Any cross-cell privilege leak (e.g., messenger_runtime -> feed.sck_posts) fails closed.
        $leakPdo = $this->createFakeAccountPdo(legacyRoles: [], leakedPair: ['messenger_runtime', 'feed.sck_posts']);
        $leakResult = $verifier->verify($leakPdo, 'account');
        self::assertFalse($leakResult['passed']);
        self::assertGreaterThan(0, $leakResult['violations']);

        // 3. Any legacy comms_social_* role fails closed.
        $legacyPdo = $this->createFakeAccountPdo(legacyRoles: ['comms_social_runtime'], leakedPair: null);
        $legacyResult = $verifier->verify($legacyPdo, 'account');
        self::assertFalse($legacyResult['passed']);
        self::assertGreaterThan(0, $legacyResult['violations']);
    }

    public function testCutoverRunnerPhase2SqlCoversAllSchemaMovesAndPartitionOwnership(): void
    {
        $runner = new MessengerFeedCutoverRunner();
        $sql = implode("\n", $runner->buildPhase2SqlStatements());

        self::assertStringContainsString('CREATE SCHEMA IF NOT EXISTS notifications AUTHORIZATION messenger_owner', $sql);
        self::assertStringContainsString('ALTER SCHEMA comms RENAME TO messenger', $sql);
        self::assertStringContainsString('ALTER SCHEMA social RENAME TO feed', $sql);
        self::assertStringContainsString('ALTER TABLE audit.msg_erasure_jobs RENAME TO sys_erasure_jobs', $sql);
        self::assertStringContainsString('ALTER TABLE audit.msg_erasure_receipts RENAME TO sys_erasure_receipts', $sql);
        self::assertStringContainsString('OWNER TO feed_maintenance', $sql);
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
}
