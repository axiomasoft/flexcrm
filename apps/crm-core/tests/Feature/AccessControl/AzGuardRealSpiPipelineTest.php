<?php

declare(strict_types=1);

namespace FlexCrm\Tests\CrmCore\Feature\AccessControl;

use AzGuard\Authorization\Internal\Query\PredicateCompiler;
use AzGuard\AzGuard;
use AzGuard\Contracts\Authorization\EvaluationContext;
use AzGuard\Contracts\Sources\DynamicRoleSource;
use AzGuard\Kernel\Decision\AccessRequest;
use AzGuard\Kernel\Identity\PermissionKey;
use AzGuard\Kernel\Identity\SubjectRef;
use Closure;
use FlexChassis\Kernel\Entitlements\EntitlementDecision;
use FlexChassis\Kernel\Entitlements\TariffGatePort;
use FlexChassis\Outbox\Intent\UuidV7;
use FlexChassis\Wire\WireError;
use FlexCrm\Modules\AccessControl\Application\BatchAuthorizationAdapter;
use FlexCrm\Modules\AccessControl\Contracts\AccessPipelinePort;
use FlexCrm\Modules\AccessControl\Infrastructure\AzGuard\DatabaseDynamicRoleSource;
use FlexCrm\Modules\AccessControl\Infrastructure\AzGuard\PreResolvedOrgScopeCompiler;
use FlexCrm\Modules\AccessControl\Infrastructure\AzGuard\TariffEntitlementRestriction;
use FlexCrm\Modules\AccessControl\Infrastructure\AzGuard\TenantDynamicConnectionResolver;
use FlexCrm\Modules\OrgStructure\Presentation\Http\Requests\OrgAccessProof;
use FlexCrm\Tests\CrmCore\Feature\OrgStructure\OrgHttpPostgresTestCase;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Http\Request;
use PHPUnit\Framework\Attributes\Group;
use Tenant\Contracts\Runtime\TenantRuntime;
use Tenant\Data\Context\Purpose;
use Tenant\Data\Context\Selection;

require_once dirname(__DIR__).'/OrgStructure/OrgRestApiTest.php';

abstract class AccessPipelinePostgresCase extends OrgHttpPostgresTestCase
{
    private bool $startedPostgres = false;

    protected function setUp(): void {}

    protected function startPostgres(): void
    {
        $this->startedPostgres = true;
        parent::setUp();
    }

    protected function tearDown(): void
    {
        if ($this->startedPostgres) {
            parent::tearDown();
        }
    }

    protected function seedRole(string $slug, array $permissions): array
    {
        $id = UuidV7::generate();
        $assignment = UuidV7::generate();
        $session = UuidV7::generate();
        $key = hash('sha256', $session);
        $this->admin->transaction(function () use ($id, $slug, $assignment, $session, $key, $permissions): void {
            $this->admin->table('access.acc_roles')->insert([
                'id' => $id, 'company_id' => self::COMPANY, 'code' => $slug, 'name' => $slug, 'scope_ceiling' => 'holding_all',
            ]);
            foreach ($permissions as $permission => $definition) {
                [$module, $entity, $action] = explode('.', $permission);
                $this->admin->table('access.acc_role_permissions')->insert([
                    'role_id' => $id, 'module_key' => $module, 'entity_key' => $entity, 'action' => $action,
                    'permission_key' => $permission, 'data_scope' => $definition['scope'] ?? 'company',
                    'effect' => $definition['effect'] ?? 'allow',
                    'field_policy_json' => json_encode($definition['fields'] ?? ['default_mode' => 'read_write'], JSON_THROW_ON_ERROR),
                ]);
            }
            $this->admin->table('access.acc_user_role_assignments')->insert([
                'id' => $assignment, 'principal_type' => 'user', 'principal_id' => self::ACTOR,
                'role_id' => $id, 'company_id' => self::COMPANY,
            ]);
            $this->admin->table('access.acc_active_role_sessions')->insert([
                'id' => $session, 'session_key' => $key, 'channel' => 'web_session', 'principal_type' => 'user',
                'principal_id' => self::ACTOR, 'company_id' => self::COMPANY,
                'active_role_id' => $id, 'assignment_id' => $assignment,
                'bound_role_revision' => (int) $this->admin->table('access.acc_roles')->where('id', $id)->value('role_revision'),
            ]);
        });

        return ['id' => $id, 'slug' => $slug, 'key' => $key, 'session' => $session, 'assignment' => $assignment, 'permissions' => array_keys($permissions)];
    }

    protected function proof(array $role): OrgAccessProof
    {
        $revision = $this->admin->table('access.acc_roles')->where('id', $role['id'])->value('role_revision');
        $sessionEpoch = $this->admin->table('access.acc_active_role_sessions')->where('id', $role['session'])->value('session_epoch');
        $accessEpoch = $this->accessEpoch();

        return new OrgAccessProof(self::ACCOUNT, self::COMPANY, self::ACTOR, $role['id'], 'spa', self::ACTOR,
            $accessEpoch, 1, $this->epoch(), $role['permissions'], sessionEpoch: (int) $sessionEpoch,
            roleRevision: (int) $revision, sessionKey: $role['key']);
    }

    protected function accessEpoch(): int
    {
        return (int) $this->admin->table('access.acc_epoch_fence')->where('principal_type', 'user')
            ->where('principal_id', self::ACTOR)->where('company_id', self::COMPANY)->value('access_epoch');
    }

    protected function selectRole(array $role): Selection
    {
        return $this->selection($this->scopeRef([
            'activeRoleId' => $role['id'], 'activeRoleSlug' => $role['slug'], 'orgEpoch' => (string) $this->epoch(),
        ]));
    }

    protected function asRole(array $role, Closure $work): mixed
    {
        $request = Request::create('/_access_fixture');
        $request->attributes->set(OrgAccessProof::class, $this->proof($role));
        $this->app->instance('request', $request);

        return $this->app->make(TenantRuntime::class)->run($this->selectRole($role), new Purpose('tenant:http'), $work);
    }

    protected function pipeline(): AccessPipelinePort
    {
        return $this->app->make(AccessPipelinePort::class);
    }
}

final class AzGuardRealSpiPipelineTest extends AccessPipelinePostgresCase
{
    #[Group('unit')]
    public function testRealPanelRegistersTheDynamicSourceAndCacheableConfiguration(): void
    {
        $this->app = $this->bootRuntime(static fn () => self::fail('Opening a PostgreSQL connection during panel compilation'));
        $panel = $this->app->make(AzGuard::class)->panel('crm')->definition();
        $sources = array_column($panel->sources(), null, 'id');
        self::assertSame(DatabaseDynamicRoleSource::class, $sources['dynamic_roles']->class);
        self::assertContains(DynamicRoleSource::class, $sources['dynamic_roles']->capabilities);
        self::assertFalse($this->app->make(TariffEntitlementRestriction::class)->exemptsSuperAdmin());
        self::assertSame('tenant', $this->app['config']->get('database.default'));
        $config = $this->app['config']->get('azguard');
        self::assertSame($config, unserialize(serialize($config), ['allowed_classes' => false]));
        self::assertStringEndsWith('FlexCrmAzGuardTransactionContextInitializer', $config['storages']['default']['transaction_initializer']);
    }

    #[Group('unit')]
    public function testAdaptivePredicateShapeAndStableBatchCorrelation(): void
    {
        $ids = array_map(static fn (int $i): string => sprintf('0194f3a0-0004-7000-8000-%012x', $i), range(1, 600));
        foreach ([0 => 'deny', 1 => 'eq', 50 => 'in', 600 => 'exists'] as $count => $expected) {
            $predicate = PreResolvedOrgScopeCompiler::departments(array_slice($ids, 0, $count), [$ids[0]]);
            self::assertSame($expected, $predicate->operation);
        }
        $adapter = new BatchAuthorizationAdapter();
        self::assertSame(['deal' => false, 47 => true], $adapter->decide(['deal' => 'deny', 47 => 'allow'],
            static fn (array $requests): iterable => array_map(static fn (string $request): bool => $request === 'allow', $requests)));
    }

    #[Group('pg-integration')]
    public function testOwnerCannotBypassTariffAndAdaptivePredicatesCompileToPostgres(): void
    {
        $this->startPostgres();
        $owner = $this->seedRole('company_owner', ['crm.deal.view' => []]);
        $gate = $this->createMock(TariffGatePort::class);
        $gate->expects(self::once())->method('requireFeature')->willReturnCallback(function (): EntitlementDecision {
            $db = $this->app->make(TenantDynamicConnectionResolver::class)->connection();
            self::assertSame(0, $db->transactionLevel());
            self::assertFalse($db->getPdo()->inTransaction());
            throw new WireError('tariff_feature_disabled', 403, 'Disabled in the verified entitlement snapshot.');
        });
        $this->app->instance(TariffGatePort::class, $gate);
        $this->asRole($owner, function (): void {
            self::assertSame('crm.deal.view', $this->pipeline()->prepare('crm.deal.view', ['id'])->permission);
            try {
                $this->pipeline()->prepare('crm.deal.view', ['id'], 'crm.leads.enabled');
                self::fail('The owner bypassed the tariff restriction.');
            } catch (WireError $error) {
                self::assertSame(['tariff_feature_disabled', 403], [$error->errorCode, $error->status]);
            }
        });
        $restriction = $this->app->make(TariffEntitlementRestriction::class);
        $request = AccessRequest::for(SubjectRef::of('user', self::ACTOR), PermissionKey::of('crm', 'crm.deal.view'));
        self::assertTrue($restriction->check($request, $this->createStub(EvaluationContext::class))->denied());

        $model = new class extends Model {
            protected $connection = 'tenant_direct';
            protected $table = 'org.org_department_members';

            public function departmentClosure(): HasMany
            {
                $closure = new class extends Model {
                    protected $connection = 'tenant_direct';
                    protected $table = 'org.org_dept_closure';
                };
                return $this->hasMany($closure::class, 'descendant_id', 'department_id');
            }
        };
        $ids = array_map(static fn (): string => UuidV7::generate(), range(1, 600));
        foreach ([0 => '1 = 0', 1 => '"department_id" = ?', 50 => '= ANY(?::uuid[])', 600 => 'org_dept_closure'] as $count => $expected) {
            $predicate = PreResolvedOrgScopeCompiler::departments(array_slice($ids, 0, $count), [$ids[0]]);
            $query = (new PredicateCompiler())->constrain($model->newQuery(), $predicate);
            self::assertStringContainsString($expected, $query->toSql());
        }
    }
}
