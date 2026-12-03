<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Access\Tests\Integration;

use AzGuard\Context\AssignmentScopePhase;
use AzGuard\Context\AssignmentScopeRuntime;
use AzGuard\Contracts\Authorization\EvaluationContext;
use AzGuard\Contracts\Scopes\QueryableAssignmentScopeDefinition;
use AzGuard\Kernel\Decision\Grant;
use AzGuard\Kernel\Identity\AccessScope;
use AzGuard\Kernel\Identity\ActorRef;
use AzGuard\Kernel\Identity\PermissionPattern;
use AzGuard\Kernel\Identity\SubjectRef;
use AzGuard\Kernel\Identity\TenantRef;
use AzGuard\Panels\Panel;
use AzGuard\Panels\PanelSettings;
use AzGuard\Panels\Reads;
use AzGuard\Panels\StateRefresh;
use DateTimeImmutable;
use FlexChassis\Kernel\Database\RlsPolicyBuilder;
use FlexCrm\Modules\Access\Infrastructure\AzGuard\OrgLtreeAssignmentScopeEvaluator;
use FlexCrm\Modules\Access\Infrastructure\AzGuard\TenantRoleAndGrantSource;
use FlexCrm\Modules\Access\Infrastructure\Persistence\PgActiveRoleSessionRepository;
use FlexCrm\Modules\Access\Infrastructure\Persistence\PgEpochFenceRepository;
use FlexCrm\Modules\Access\Infrastructure\Persistence\PgRoleAssignmentRepository;
use FlexCrm\Modules\Access\Infrastructure\Persistence\PgRoleRepository;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\PostgresConnection;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Database\Query\Grammars\PostgresGrammar;
use Illuminate\Database\Query\Processors\PostgresProcessor;
use PDO;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;

/**
 * PG 19 integration test covering:
 * 1. Dynamic custom roles on `department_subtree` (ltree), `resource` (`EntityRef`), and `pipeline` (`allowed_stage_ids`).
 * 2. Instant `SingleActiveRole` (`|active_roles| = 1`) switching via `acc_active_role_sessions`.
 * 3. Concurrent Anti-Lockout race via two parallel PG 19 connections serialized on `acc_account_epochs FOR UPDATE`.
 */
#[Group('pg-integration')]
final class DynamicRolesLtreeResourceAndAntiLockoutTest extends TestCase
{
    private const string ACCOUNT_ID = '0194f3a0-0010-7000-8000-000000000001';
    private const string COMPANY_ID = '0194f3a0-0010-7000-8000-000000000002';
    private const string SESSION_ID = '0194f3a0-0010-7000-8000-000000000003';
    private const string USER_1 = '0194f3a0-0010-7000-8000-000000000011';
    private const string USER_2 = '0194f3a0-0010-7000-8000-000000000012';
    private const string OWNER_ROLE = '0194f3a0-0010-7000-8000-000000000021';
    private const string SITE_ROLE = '0194f3a0-0010-7000-8000-000000000022';
    private const string STAGE_1 = '0194f3a0-0010-7000-8000-000000000031';
    private const string STAGE_2 = '0194f3a0-0010-7000-8000-000000000032';

    private ?string $dsn = null;
    private string $user = 'postgres';
    private string $password = '';
    private ?PDO $pdoA = null;
    private ?PDO $pdoB = null;
    private ?PostgresConnection $db = null;

    protected function setUp(): void
    {
        parent::setUp();

        $dsn = getenv('FLEXCRM_PG19_TEST_DSN');
        $user = getenv('FLEXCRM_PG19_TEST_USER') ?: 'postgres';
        $password = getenv('FLEXCRM_PG19_TEST_PASSWORD') ?: '';
        $dbName = getenv('FLEXCRM_PG19_TEST_DB') ?: 'flexcrm_test_e62';

        if (!is_string($dsn) || $dsn === '') {
            self::fail('PG 19 integration DSN (FLEXCRM_PG19_TEST_DSN) is not configured.');
        }

        $this->dsn = $dsn;
        $this->user = $user;
        $this->password = $password;
        $this->pdoA = new PDO($dsn, $user, $password, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $this->pdoB = new PDO($dsn, $user, $password, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $this->db = new PostgresConnection($this->pdoA, $dbName);

        $this->bootstrapE62Schema();
    }

    protected function tearDown(): void
    {
        if ($this->pdoA !== null && $this->pdoA->inTransaction()) {
            $this->pdoA->rollBack();
        }
        if ($this->pdoB !== null && $this->pdoB->inTransaction()) {
            $this->pdoB->rollBack();
        }
        $this->pdoA = null;
        $this->pdoB = null;
        $this->db = null;
        parent::tearDown();
    }

    public function test_dynamic_roles_ltree_resource_pipeline_and_single_active_role_switching(): void
    {
        self::assertNotNull($this->db);

        $roleRepo = new PgRoleRepository($this->db);
        $assignRepo = new PgRoleAssignmentRepository($this->db);
        $sessionRepo = new PgActiveRoleSessionRepository($this->db);
        $epochRepo = new PgEpochFenceRepository($this->db);

        $epochRepo->ensureAccountEpoch(self::ACCOUNT_ID, '0123456789abcdef');
        $epochRepo->ensureSubjectEpoch(self::ACCOUNT_ID, self::USER_1);

        $roleRepo->saveRole([
            'account_id' => self::ACCOUNT_ID,
            'id' => self::OWNER_ROLE,
            'slug' => 'system_account_owner',
            'name' => 'Account Owner',
            'archetype' => 'system_account_owner',
            'required_app_slot' => null,
            'is_system' => true,
            'is_archived' => false,
            'version' => 1,
            'created_at' => '',
            'updated_at' => '',
        ]);
        $roleRepo->replacePermissions(self::ACCOUNT_ID, self::OWNER_ROLE, [
            [
                'account_id' => self::ACCOUNT_ID,
                'role_id' => self::OWNER_ROLE,
                'permission_key' => 'org.account.manage_ownership',
                'data_scope' => 'holding_all',
                'fls_overrides' => [],
                'allowed_stage_ids' => null,
                'abac_caveat' => null,
            ],
        ]);

        $roleRepo->saveRole([
            'account_id' => self::ACCOUNT_ID,
            'id' => self::SITE_ROLE,
            'slug' => 'site_pipeline_manager',
            'name' => 'Site & Pipeline Manager',
            'archetype' => 'system_employee',
            'required_app_slot' => null,
            'is_system' => false,
            'is_archived' => false,
            'version' => 1,
            'created_at' => '',
            'updated_at' => '',
        ]);
        $roleRepo->replacePermissions(self::ACCOUNT_ID, self::SITE_ROLE, [
            [
                'account_id' => self::ACCOUNT_ID,
                'role_id' => self::SITE_ROLE,
                'permission_key' => 'sales.deal.view',
                'data_scope' => 'department_tree',
                'fls_overrides' => ['margin' => 'masked'],
                'allowed_stage_ids' => [self::STAGE_1, self::STAGE_2],
                'abac_caveat' => null,
            ],
        ]);

        $assignRepo->saveAssignment([
            'account_id' => self::ACCOUNT_ID,
            'id' => '0194f3a0-0010-7000-8000-000000000041',
            'user_id' => self::USER_1,
            'role_id' => self::OWNER_ROLE,
            'scope_kind' => 'account',
            'scope_company_id' => null,
            'scope_ltree' => null,
            'resource_ref' => null,
            'allowed_stage_ids' => null,
            'is_active' => true,
            'created_at' => '',
            'updated_at' => '',
        ]);
        $assignRepo->saveAssignment([
            'account_id' => self::ACCOUNT_ID,
            'id' => '0194f3a0-0010-7000-8000-000000000042',
            'user_id' => self::USER_1,
            'role_id' => self::SITE_ROLE,
            'scope_kind' => 'department_subtree',
            'scope_company_id' => self::COMPANY_ID,
            'scope_ltree' => 'root.region_west.branch_1',
            'resource_ref' => null,
            'allowed_stage_ids' => [self::STAGE_1],
            'is_active' => true,
            'created_at' => '',
            'updated_at' => '',
        ]);
        $assignRepo->saveAssignment([
            'account_id' => self::ACCOUNT_ID,
            'id' => '0194f3a0-0010-7000-8000-000000000043',
            'user_id' => self::USER_1,
            'role_id' => self::SITE_ROLE,
            'scope_kind' => 'resource',
            'scope_company_id' => self::COMPANY_ID,
            'scope_ltree' => null,
            'resource_ref' => 'construction.site:0194f3a0-0010-7000-8000-000000000099',
            'allowed_stage_ids' => null,
            'is_active' => true,
            'created_at' => '',
            'updated_at' => '',
        ]);

        // Switch to OWNER_ROLE -> grants only OWNER_ROLE permissions
        $s1 = $sessionRepo->switchActiveRole(
            self::ACCOUNT_ID,
            self::SESSION_ID,
            self::USER_1,
            self::OWNER_ROLE,
            '0194f3a0-0010-7000-8000-000000000041',
            self::COMPANY_ID,
        );

        $source = new TenantRoleAndGrantSource($roleRepo, $assignRepo, $sessionRepo, $epochRepo);
        $tenant = TenantRef::of('account', self::ACCOUNT_ID);
        $ctx = $this->makeContext($tenant, self::USER_1);
        $subject = SubjectRef::of('user', self::USER_1);

        $ownerGrants = iterator_to_array($source->grants($subject, [AccessScope::in($tenant)], $ctx), false);
        self::assertCount(1, $ownerGrants);
        self::assertSame('org.account.manage_ownership', $ownerGrants[0]->pattern->local());

        // Switch single active role to SITE_ROLE -> instant role switch, epoch incremented, owner grant gone
        $s2 = $sessionRepo->switchActiveRole(
            self::ACCOUNT_ID,
            self::SESSION_ID,
            self::USER_1,
            self::SITE_ROLE,
            '0194f3a0-0010-7000-8000-000000000042',
            self::COMPANY_ID,
        );
        self::assertGreaterThan($s1['role_epoch'], $s2['role_epoch']);

        $siteGrants = iterator_to_array($source->grants($subject, [AccessScope::in($tenant)], $ctx), false);
        foreach ($siteGrants as $grant) {
            self::assertNotSame('org.account.manage_ownership', $grant->pattern->local());
        }

        // Verify adaptive <= 128 vs > 128 ltree threshold against PG 19 ext.ltree
        $evaluator = new OrgLtreeAssignmentScopeEvaluator();
        $definition = $this->createMock(QueryableAssignmentScopeDefinition::class);
        $panel = $ctx->panel();
        $scope = AccessScope::in($tenant);

        $smallDeptIds = array_map(
            static fn (int $i): string => sprintf('0194f3a0-0010-7000-8100-%012x', $i),
            range(1, 128),
        );
        $smallRuntime = new AssignmentScopeRuntime(
            panel: $panel,
            scope: $scope,
            subject: $subject,
            user: null,
            role: null,
            grant: Grant::of(PermissionPattern::of('crm', 'sales.deal.view'), 'dynamic_roles', $scope, fields: [
                'scope_kind' => 'department_subtree',
                'department_ids' => $smallDeptIds,
                'scope_ltree' => 'root.region_west',
            ]),
            actor: null,
            actorModel: null,
            now: new DateTimeImmutable(),
            phase: AssignmentScopePhase::Access,
        );
        $smallBuilder = $this->makePgBuilder();
        self::assertTrue($evaluator->eligibleContexts($smallRuntime, $definition, $smallBuilder));
        self::assertStringContainsString('department_id = ANY(?::uuid[])', $smallBuilder->toSql());

        $largeDeptIds = array_map(
            static fn (int $i): string => sprintf('0194f3a0-0010-7000-8200-%012x', $i),
            range(1, 129),
        );
        $largeRuntime = new AssignmentScopeRuntime(
            panel: $panel,
            scope: $scope,
            subject: $subject,
            user: null,
            role: null,
            grant: Grant::of(PermissionPattern::of('crm', 'sales.deal.view'), 'dynamic_roles', $scope, fields: [
                'scope_kind' => 'department_subtree',
                'department_ids' => $largeDeptIds,
                'scope_ltree' => 'root.region_west',
            ]),
            actor: null,
            actorModel: null,
            now: new DateTimeImmutable(),
            phase: AssignmentScopePhase::Access,
        );
        $largeBuilder = $this->makePgBuilder();
        self::assertTrue($evaluator->eligibleContexts($largeRuntime, $definition, $largeBuilder));
        self::assertStringContainsString('dept_path <@ ?::ext.ltree', $largeBuilder->toSql());

        // Live PG 19 GiST ext.ltree query verification with > 128 ltree nodes
        $ltreeMatchCount = $this->db->selectOne(<<<'SQL'
            WITH nodes AS (
                SELECT ('root.region_west.branch_' || gs::text)::ext.ltree AS dept_path
                  FROM pg_catalog.generate_series(1, 130) AS gs
            )
            SELECT count(*)::int AS cnt
              FROM nodes
             WHERE dept_path <@ ?::ext.ltree
            SQL, ['root.region_west'], false);
        self::assertSame(130, (int) ($ltreeMatchCount->cnt ?? 0));
    }

    public function test_concurrent_anti_lockout_race_protects_last_account_owner(): void
    {
        self::assertNotNull($this->pdoA);
        self::assertNotNull($this->pdoB);
        self::assertNotNull($this->db);
        self::assertNotNull($this->dsn);

        $roleRepo = new PgRoleRepository($this->db);
        $assignRepo = new PgRoleAssignmentRepository($this->db);
        $epochRepo = new PgEpochFenceRepository($this->db);

        $epochRepo->ensureAccountEpoch(self::ACCOUNT_ID, '0123456789abcdef');
        $roleRepo->saveRole([
            'account_id' => self::ACCOUNT_ID,
            'id' => self::OWNER_ROLE,
            'slug' => 'system_account_owner',
            'name' => 'Account Owner',
            'archetype' => 'system_account_owner',
            'required_app_slot' => null,
            'is_system' => true,
            'is_archived' => false,
            'version' => 1,
            'created_at' => '',
            'updated_at' => '',
        ]);
        $roleRepo->replacePermissions(self::ACCOUNT_ID, self::OWNER_ROLE, [
            [
                'account_id' => self::ACCOUNT_ID,
                'role_id' => self::OWNER_ROLE,
                'permission_key' => 'org.account.manage_ownership',
                'data_scope' => 'holding_all',
                'fls_overrides' => [],
                'allowed_stage_ids' => null,
                'abac_caveat' => null,
            ],
        ]);

        $assign1 = '0194f3a0-0010-7000-8000-000000000051';
        $assign2 = '0194f3a0-0010-7000-8000-000000000052';
        foreach ([[$assign1, self::USER_1], [$assign2, self::USER_2]] as [$aid, $uid]) {
            $assignRepo->saveAssignment([
                'account_id' => self::ACCOUNT_ID,
                'id' => $aid,
                'user_id' => $uid,
                'role_id' => self::OWNER_ROLE,
                'scope_kind' => 'account',
                'scope_company_id' => null,
                'scope_ltree' => null,
                'resource_ref' => null,
                'allowed_stage_ids' => null,
                'is_active' => true,
                'created_at' => '',
                'updated_at' => '',
            ]);
        }

        // Connection A deletes owner 1 inside an open transaction (acquires FOR UPDATE row lock on acc_account_epochs)
        $this->pdoA->beginTransaction();
        $stmtA = $this->pdoA->prepare('DELETE FROM access.acc_role_assignments WHERE account_id = ?::uuid AND id = ?::uuid');
        $stmtA->execute([self::ACCOUNT_ID, $assign1]);

        // Connection B runs concurrently in a child process and MUST block on acc_account_epochs FOR UPDATE until A commits
        $workerScript = <<<'PHP'
            $dsn = getenv('FLEXCRM_PG19_TEST_DSN');
            $user = getenv('FLEXCRM_PG19_TEST_USER') ?: 'postgres';
            $pass = getenv('FLEXCRM_PG19_TEST_PASSWORD') ?: '';
            $accountId = $argv[1];
            $assignId = $argv[2];
            $pdo = new PDO($dsn, $user, $pass, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
            $pdo->beginTransaction();
            try {
                $stmt = $pdo->prepare('DELETE FROM access.acc_role_assignments WHERE account_id = ?::uuid AND id = ?::uuid');
                $stmt->execute([$accountId, $assignId]);
                $pdo->commit();
                echo json_encode(['ok' => true], JSON_THROW_ON_ERROR);
            } catch (PDOException $e) {
                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }
                echo json_encode(['ok' => false, 'code' => $e->getCode(), 'message' => $e->getMessage()], JSON_THROW_ON_ERROR);
            }
            PHP;

        $descriptors = [
            0 => ['pipe', 'r'],
            1 => ['pipe', 'w'],
            2 => ['pipe', 'w'],
        ];
        $proc = proc_open([PHP_BINARY, '-r', $workerScript, '--', self::ACCOUNT_ID, $assign2], $descriptors, $pipes);
        self::assertIsResource($proc);
        fclose($pipes[0]);

        // Wait until Connection B is visibly blocked waiting on the PG row lock before Connection A commits
        $blocked = false;
        $deadline = microtime(true) + 3.0;
        while (microtime(true) < $deadline) {
            $lockRow = $this->pdoB->query(<<<'SQL'
                SELECT count(*)::int AS waiting
                  FROM pg_catalog.pg_stat_activity
                 WHERE wait_event_type = 'Lock'
                   AND state = 'active'
                   AND query LIKE '%acc_role_assignments%'
                SQL)->fetch(PDO::FETCH_ASSOC);
            if (is_array($lockRow) && (int) ($lockRow['waiting'] ?? 0) >= 1) {
                $blocked = true;
                break;
            }
            usleep(20_000);
        }
        self::assertTrue($blocked, 'Connection B must block on acc_account_epochs FOR UPDATE while Connection A is uncommitted.');

        // Now commit A -> B unblocks, observes 0 remaining owners, and fails with P0001 access.last_account_owner_protected
        $this->pdoA->commit();

        $stdout = (string) stream_get_contents($pipes[1]);
        $stderr = (string) stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $exitCode = proc_close($proc);

        self::assertSame(0, $exitCode, 'Child worker failed: '.$stderr);
        $decoded = json_decode($stdout, true, 16, JSON_THROW_ON_ERROR);
        self::assertIsArray($decoded);
        self::assertFalse($decoded['ok'] ?? true, 'Expected Anti-Lockout trigger to reject concurrent removal of the last account owner.');
        self::assertSame('P0001', $decoded['code'] ?? null);
        self::assertStringContainsString('access.last_account_owner_protected', (string) ($decoded['message'] ?? ''));

        self::assertGreaterThanOrEqual(1, $assignRepo->countActiveOwnershipHolders(self::ACCOUNT_ID));
    }

    private function bootstrapE62Schema(): void
    {
        self::assertNotNull($this->pdoA);
        self::assertNotNull($this->db);
        $this->pdoA->exec('CREATE SCHEMA IF NOT EXISTS ext; CREATE EXTENSION IF NOT EXISTS ltree SCHEMA ext; CREATE EXTENSION IF NOT EXISTS btree_gist SCHEMA ext;');
        $this->pdoA->exec('CREATE SCHEMA IF NOT EXISTS access;');

        $migration = require dirname(__DIR__, 5).'/apps/crm/database/migrations/2026_12_01_000602_create_access_roles_scopes_epochs_and_antilockout.php';
        $upTenant = new ReflectionMethod($migration, 'upTenant');
        $this->pdoA->beginTransaction();
        try {
            $upTenant->invoke($migration, $this->db, new RlsPolicyBuilder($this->db, 'access'));
            $this->pdoA->commit();
        } catch (\Throwable $error) {
            if ($this->pdoA->inTransaction()) {
                $this->pdoA->rollBack();
            }
            throw $error;
        }
    }

    /**
     * @return Builder<Model>
     */
    private function makePgBuilder(): Builder
    {
        self::assertNotNull($this->db);
        $grammar = new PostgresGrammar($this->db);
        $query = new QueryBuilder($this->db, $grammar, new PostgresProcessor());
        $query->from('org.departments');
        $builder = new Builder($query);
        $builder->setModel(new class extends Model {
            protected $table = 'org.departments';
        });

        return $builder;
    }

    private function makeContext(TenantRef $tenant, string $actorId): EvaluationContext
    {
        $panel = new Panel(
            id: 'crm',
            label: 'CRM',
            default: true,
            settings: new PanelSettings(null, null, 300, 1, Reads::Primary, StateRefresh::Request, false, []),
            subjectModels: [],
            pluginIds: [],
        );
        $scope = AccessScope::in($tenant);
        $ctx = $this->createMock(EvaluationContext::class);
        $ctx->method('panel')->willReturn($panel);
        $ctx->method('scope')->willReturn($scope);
        $ctx->method('scopes')->willReturn([$scope->context]);
        $ctx->method('now')->willReturn(new DateTimeImmutable());
        $ctx->method('actor')->willReturn(ActorRef::of('user', $actorId));

        return $ctx;
    }
}
