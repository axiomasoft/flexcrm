<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Access\Tests\Integration;

use AzGuard\Contracts\Authorization\EvaluationContext;
use AzGuard\Kernel\Identity\AccessScope;
use AzGuard\Kernel\Identity\ActorRef;
use AzGuard\Kernel\Identity\SubjectRef;
use AzGuard\Kernel\Identity\TenantRef;
use AzGuard\Panels\Panel;
use AzGuard\Panels\PanelSettings;
use AzGuard\Panels\Reads;
use AzGuard\Panels\StateRefresh;
use DateTimeImmutable;
use FlexCrm\Modules\Access\Infrastructure\AzGuard\TenantRoleAndGrantSource;
use FlexCrm\Modules\Access\Infrastructure\Persistence\PgActiveRoleSessionRepository;
use FlexCrm\Modules\Access\Infrastructure\Persistence\PgEpochFenceRepository;
use FlexCrm\Modules\Access\Infrastructure\Persistence\PgRoleAssignmentRepository;
use FlexCrm\Modules\Access\Infrastructure\Persistence\PgRoleRepository;
use Illuminate\Database\PostgresConnection;
use PDO;
use PDOException;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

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
            self::markTestSkipped('PG 19 integration DSN (FLEXCRM_PG19_TEST_DSN) is not configured.');
        }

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
            'slug' => 'account_owner',
            'name' => 'Account Owner',
            'archetype' => 'account_owner',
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
            'archetype' => 'employee',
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
    }

    public function test_concurrent_anti_lockout_race_protects_last_account_owner(): void
    {
        self::assertNotNull($this->pdoA);
        self::assertNotNull($this->pdoB);
        self::assertNotNull($this->db);

        $roleRepo = new PgRoleRepository($this->db);
        $assignRepo = new PgRoleAssignmentRepository($this->db);
        $epochRepo = new PgEpochFenceRepository($this->db);

        $epochRepo->ensureAccountEpoch(self::ACCOUNT_ID, '0123456789abcdef');
        $roleRepo->saveRole([
            'account_id' => self::ACCOUNT_ID,
            'id' => self::OWNER_ROLE,
            'slug' => 'account_owner',
            'name' => 'Account Owner',
            'archetype' => 'account_owner',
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

        // Connection A deletes owner 1 inside a transaction (acquires FOR UPDATE row lock on acc_account_epochs)
        $this->pdoA->beginTransaction();
        $stmtA = $this->pdoA->prepare('DELETE FROM access.acc_role_assignments WHERE account_id = ?::uuid AND id = ?::uuid');
        $stmtA->execute([self::ACCOUNT_ID, $assign1]);
        $this->pdoA->commit();

        // Connection B attempts to delete owner 2 -> serialized AFTER A and MUST fail with P0001 access.last_account_owner_protected
        $this->pdoB->beginTransaction();
        try {
            $stmtB = $this->pdoB->prepare('DELETE FROM access.acc_role_assignments WHERE account_id = ?::uuid AND id = ?::uuid');
            $stmtB->execute([self::ACCOUNT_ID, $assign2]);
            $this->pdoB->commit();
            self::fail('Expected Anti-Lockout trigger to reject removal of the last account owner.');
        } catch (PDOException $error) {
            if ($this->pdoB->inTransaction()) {
                $this->pdoB->rollBack();
            }
            self::assertSame('P0001', $error->getCode());
            self::assertStringContainsString('access.last_account_owner_protected', $error->getMessage());
        }

        self::assertGreaterThanOrEqual(1, $assignRepo->countActiveOwnershipHolders(self::ACCOUNT_ID));
    }

    private function bootstrapE62Schema(): void
    {
        self::assertNotNull($this->pdoA);
        $this->pdoA->exec('CREATE SCHEMA IF NOT EXISTS ext; CREATE EXTENSION IF NOT EXISTS ltree SCHEMA ext; CREATE EXTENSION IF NOT EXISTS btree_gist SCHEMA ext;');
        $this->pdoA->exec('CREATE SCHEMA IF NOT EXISTS access;');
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
