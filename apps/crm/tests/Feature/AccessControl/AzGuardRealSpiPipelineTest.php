<?php

declare(strict_types=1);

namespace FlexCrm\Tests\CrmCore\Feature\AccessControl;

use AzGuard\Authorization\Internal\Query\PredicateCompiler;
use AzGuard\AzGuard;
use AzGuard\Contracts\Authorization\EvaluationContext;
use AzGuard\Contracts\Sources\ProvidesGrants;
use AzGuard\Kernel\Decision\AccessRequest;
use AzGuard\Kernel\Decision\DecisionReason;
use AzGuard\Kernel\Identity\AccessScope;
use AzGuard\Kernel\Identity\PermissionKey;
use AzGuard\Kernel\Identity\SubjectRef;
use AzGuard\Kernel\Identity\TenantRef;
use AzGuard\Panels\PanelBuilder;
use AzGuard\Roles\SuperAdminRole;
use Closure;
use FlexChassis\Kernel\Json\JcsCanonicalizer;
use FlexCrm\Modules\Access\Application\Services\SignedTariffGate;
use FlexChassis\Kernel\Entitlements\EntitlementDecision;
use FlexChassis\Kernel\Entitlements\TariffGatePort;
use FlexChassis\Kernel\Identifiers\UuidV7;
use FlexChassis\Wire\WireError;
use FlexCrm\Modules\Access\Application\BatchAuthorizationAdapter;
use FlexCrm\Modules\Access\Contracts\AccessPipeline;
use FlexCrm\Modules\Access\Infrastructure\AzGuard\Panels\CrmUserSubject;
use FlexCrm\Modules\Access\Infrastructure\AzGuard\Panels\FlexCrmAccessPanelProvider;
use FlexCrm\Modules\Access\Infrastructure\AzGuard\DatabaseDynamicRoleSource;
use FlexCrm\Modules\Access\Infrastructure\AzGuard\PreResolvedOrgScopeCompiler;
use FlexCrm\Modules\Access\Infrastructure\AzGuard\TariffEntitlementRestriction;
use FlexCrm\Modules\Access\Infrastructure\AzGuard\TenantDynamicConnectionResolver;
use FlexCrm\Modules\Organization\Presentation\Http\Requests\OrgAccessProof;
use FlexCrm\Tests\CrmCore\Feature\OrgStructure\OrgHttpPostgresTestCase;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Foundation\Application;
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
        $canonical = new JcsCanonicalizer();
        $pair = sodium_crypto_sign_keypair();
        $payload = [
            'schema_version' => 2, 'key_id' => 'department', 'account_id' => self::ACCOUNT, 'policy_epoch' => 1,
            'billing_state' => 'active', 'base_plan' => ['purchased_seats' => 10], 'features' => ['org.holding_mode' => true],
            'limits' => ['org.departments.max' => 10],
            'expires_at' => gmdate('c', time() + 300), 'stale_until' => gmdate('c', time() + 600),
        ];
        $signature = sodium_crypto_sign_detached(SignedTariffGate::SNAPSHOT_DOMAIN_PREFIX.$canonical->canonicalizeValue($payload),
            sodium_crypto_sign_secretkey($pair));
        $payload['signature_ed25519'] = sodium_bin2base64($signature, SODIUM_BASE64_VARIANT_URLSAFE_NO_PADDING);
        $this->app->instance(SignedTariffGate::class, new SignedTariffGate(['department' => sodium_crypto_sign_publickey($pair)],
            static function (string $account) use ($canonical, $payload): string {
                self::assertSame(self::ACCOUNT, $account);

                return $canonical->canonicalizeValue($payload);
            }));
        sodium_memzero($pair);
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
        $session = $this->admin->transaction(function () use ($id, $slug, $permissions): array {
            $this->insertAccessRole($id, $slug, $permissions);

            return $this->insertWebSession($id, self::ACTOR);
        });

        return ['id' => $id, 'slug' => $slug, 'permissions' => array_keys($permissions)] + $session;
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

    protected function pipeline(): AccessPipeline
    {
        return $this->app->make(AccessPipeline::class);
    }
}

final class AzGuardRealSpiPipelineTest extends AccessPipelinePostgresCase
{
    private bool $withSuperAdmin = false;

    protected function configureRuntime(Application $app): void
    {
        if ($this->withSuperAdmin) {
            $app->make(AzGuard::class)->configurePanel('crm', static fn (PanelBuilder $panel) => $panel->roles([SuperAdminRole::class]));
        }
    }

    #[Group('unit')]
    public function testRealPanelRegistersTheDynamicSourceAndCacheableConfiguration(): void
    {
        $this->app = $this->bootRuntime(static fn () => self::fail('Opening a PostgreSQL connection during panel compilation'));
        $panel = $this->app->make(AzGuard::class)->panel('crm')->definition();
        $sources = array_column($panel->sources(), null, 'id');
        self::assertSame(DatabaseDynamicRoleSource::class, $sources['dynamic_roles']->class);
        self::assertContains(ProvidesGrants::class, $sources['dynamic_roles']->capabilities);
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
        $this->withSuperAdmin = true;
        $this->startPostgres();
        $owner = $this->seedRole('company_owner', ['crm.deal.view' => []]);
        $tenant = TenantRef::of('account', self::ACCOUNT);
        $this->admin->table('access.azg_role_grants')->insert([
            'panel' => 'crm', 'role' => 'superadmin', 'tenant_key' => $tenant->key(),
            'tenant_type' => 'account', 'tenant_id' => self::ACCOUNT, 'context_key' => 'global',
            'subject_type' => 'user', 'subject_id' => self::ACTOR,
            'meta' => json_encode(['role_id' => $owner['id']], JSON_THROW_ON_ERROR),
        ]);
        $gate = $this->createMock(TariffGatePort::class);
        $gate->method('withinRequest')->willReturnCallback(static fn (Closure $work): mixed => $work());
        $gate->expects(self::once())->method('requireFeature')->willReturnCallback(function (): EntitlementDecision {
            $db = $this->app->make(TenantDynamicConnectionResolver::class)->connection();
            self::assertSame(0, $db->transactionLevel());
            self::assertFalse($db->getPdo()->inTransaction());
            throw new WireError('tariff_feature_disabled', 403, 'Disabled in the verified entitlement snapshot.');
        });
        $this->app->instance(TariffGatePort::class, $gate);
        $this->asRole($owner, function () use ($tenant): void {
            $subject = (new CrmUserSubject())->forceFill(['id' => self::ACTOR]);
            $subject->exists = true;
            $request = AccessRequest::for(SubjectRef::of('user', self::ACTOR), PermissionKey::of('crm', 'crm.deal.view'))
                ->inScope(AccessScope::in($tenant))->withSubjectModel($subject)->onPrimary();
            $panel = $this->app->make(AzGuard::class)->panel('crm')->inTenant($tenant);
            $db = $this->app->make(TenantDynamicConnectionResolver::class)->connection();
            $adapter = new FlexCrmAccessPanelProvider($this->app);
            self::assertSame('crm.deal.view', $this->pipeline()->prepare('crm.deal.view', ['id'])->permission);
            $allowed = $adapter->withReadSnapshot($db, 'crm.deal.view', null, false, null, static fn () => $panel->decide($request));
            self::assertSame(DecisionReason::SuperAdmin, $allowed->reason);
            try {
                $adapter->withReadSnapshot($db, 'crm.deal.view', 'crm.leads.enabled', false, null, static function () use ($panel, $request): void {
                    $denied = $panel->explain($request);
                    self::assertFalse($denied->decision()->allowed());
                    self::assertSame(DecisionReason::Restricted, $denied->decision()->reason);
                    self::assertSame('tariff_entitlement', $denied->decision()->component);
                    self::assertContains('qualified', array_column(array_filter($denied->steps(),
                        static fn (array $step): bool => $step['stage'] === 'superadmin'), 'result'));
                    self::assertContains('tariff_feature_disabled', array_column($denied->steps(), 'result'));
                });
                self::fail('The owner bypassed the tariff restriction.');
            } catch (WireError $error) {
                self::assertSame(['tariff_feature_disabled', 403], [$error->errorCode, $error->status]);
            }
        });
        $this->asRole($owner, function (): void {
            $model = new class extends Model {
                protected $connection = 'tenant';
                protected $table = 'org.org_department_members';

                public function departmentClosure(): HasMany
                {
                    $closure = new class extends Model {
                        protected $connection = 'tenant';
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
        });
    }

    #[Group('pg-integration')]
    public function testAuditorGroupExceptionRestrictsPointAndCollectionReads(): void
    {
        $this->startPostgres();
        $permissions = array_fill_keys(['tsk.task.view', 'workflows.approval.view'], [
            'scope' => 'none', 'condition' => ['include_member_of_group' => true],
        ]);
        $role = $this->seedRole('external_auditor', $permissions);
        $memberGroup = $this->departments[0];
        $this->admin->table('org.org_department_members')->insert([
            'company_id' => self::COMPANY, 'department_id' => $memberGroup, 'user_id' => self::ACTOR, 'role' => 'member',
        ]);
        // Stand-in for a resource with a groupMembers relationship.
        $resource = new class extends Model {
            protected $connection = 'tenant';
            protected $table = 'org.org_departments';
            protected $keyType = 'string';
            public $incrementing = false;

            public function groupMembers(): HasMany
            {
                $membership = new class extends Model {
                    protected $connection = 'tenant';
                    protected $table = 'org.org_department_members';
                };

                return $this->hasMany($membership::class, 'department_id');
            }
        };
        $this->asRole($role, function () use ($permissions, $memberGroup, $resource): void {
            foreach (array_keys($permissions) as $permission) {
                $facts = ['company_id' => self::COMPANY];
                $allowed = $this->pipeline()->prepare($permission, ['id'], resource: $facts + ['group_member_ids' => [self::ACTOR]]);
                self::assertSame('none', $allowed->dataScope);
                try {
                    $this->pipeline()->prepare($permission, ['id'], resource: $facts + ['group_member_ids' => [$this->member]]);
                    self::fail('A nonmember could read a group resource.');
                } catch (WireError $error) {
                    self::assertSame('authorization_denied', $error->errorCode);
                }

                $collection = $this->pipeline()->prepare($permission, ['id'], collection: true);
                $adapter = new FlexCrmAccessPanelProvider($this->app);
                $predicate = $adapter->withReadSnapshot($collection->connection, $permission, null, false, null, function () use ($permission, $resource) {
                    $request = AccessRequest::for(SubjectRef::of('user', self::ACTOR), PermissionKey::of('crm', $permission));

                    return $this->app->make(PreResolvedOrgScopeCompiler::class)->predicate(
                        $request, $resource::class, $this->createStub(EvaluationContext::class),
                    );
                });
                $ids = $this->pipeline()->execute($collection, static fn () => (new PredicateCompiler())
                    ->constrain($resource->newQuery(), $predicate)->pluck('id')->all());
                self::assertSame([$memberGroup], $ids);
            }
        });
    }

    #[Group('pg-integration')]
    public function testSessionRevisionMustStillMatchAtExecution(): void
    {
        $this->startPostgres();
        $role = $this->seedRole('company_admin', ['crm.deal.view' => []]);
        $this->asRole($role, function () use ($role): void {
            $grant = $this->pipeline()->prepare('crm.deal.view', ['id']);
            self::assertSame(1, $this->admin->table('access.acc_active_role_sessions')
                ->where('id', $role['session'])->update(['bound_role_revision' => $grant->roleRevision + 1]));
            try {
                $this->pipeline()->execute($grant, static fn () => self::fail('Stale session reached the handler.'));
                self::fail('Execution accepted a stale session.');
            } catch (WireError $error) {
                self::assertSame('authorization_stale_revoked', $error->errorCode);
            }
        });
    }

    #[Group('pg-integration')]
    public function testRoleGrantCannotExpandAdmittedPermissions(): void
    {
        $this->startPostgres();
        $role = $this->seedRole('company_admin', ['crm.deal.view' => [], 'crm.deal.edit' => []]);
        $role['permissions'] = ['crm.deal.view'];
        $this->asRole($role, function (): void {
            self::assertSame('crm.deal.view', $this->pipeline()->prepare('crm.deal.view', ['id'])->permission);
            $this->expectException(WireError::class);
            $this->expectExceptionMessage('The requested operation is unavailable.');
            $this->pipeline()->prepare('crm.deal.edit', ['id']);
        });
    }
}
