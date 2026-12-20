<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Access\Infrastructure\AzGuard\Panels;

use AzGuard\AzGuard;
use AzGuard\Contracts\Scopes\ProvidesAccessScope;
use AzGuard\Kernel\Decision\AccessRequest;
use AzGuard\Kernel\Identity\AccessScope;
use AzGuard\Kernel\Identity\PermissionKey;
use AzGuard\Kernel\Identity\SubjectRef;
use AzGuard\Kernel\Identity\TenantRef;
use AzGuard\Panels\PanelBuilder;
use AzGuard\Panels\PanelProvider;
use AzGuard\Panels\Reads;
use AzGuard\Panels\StateRefresh;
use AzGuard\Panels\Internal\PanelRegistry;
use AzGuard\Schema\Field;
use AzGuard\Schema\FieldTarget;
use AzGuard\Sources\Database\DatabaseSource;
use AzGuard\Storage\Internal\StorageRegistry;
use AzGuard\Tenancy\ModelTenantDefinition;
use AzGuard\Tenancy\TenantPolicy;
use Closure;
use FlexChassis\Kernel\Entitlements\TariffGatePort;
use FlexChassis\Wire\WireError;
use FlexCrm\Modules\Access\Application\BatchAuthorizationAdapter;
use FlexCrm\Modules\Access\Application\DualNarrowingPolicyCombiner;
use FlexCrm\Modules\Access\Application\SixStageAccessPipeline;
use FlexCrm\Modules\Access\Contracts\PreparedAuthorization;
use FlexCrm\Modules\Access\Contracts\ResolvedFieldPolicy;
use FlexCrm\Modules\Access\Infrastructure\AzGuard\ActiveRoleGrantCondition;
use FlexCrm\Modules\Access\Infrastructure\AzGuard\CompanyScopeResolver;
use FlexCrm\Modules\Access\Infrastructure\AzGuard\DatabaseDynamicRoleSource;
use FlexCrm\Modules\Access\Infrastructure\AzGuard\FlexCrmAccessContext;
use FlexCrm\Modules\Access\Infrastructure\AzGuard\FlexCrmTenantResolver;
use FlexCrm\Modules\Access\Infrastructure\AzGuard\TariffEntitlementRestriction;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Foundation\Application;
use Packman\Plugins\Contracts\Registry\PluginInspector;

final class FlexCrmAccessPanelProvider extends PanelProvider
{
    public static function getId(): string { return 'crm'; }

    public static function compileExtensions(Application $app): void
    {
        $config = $app->make('config');
        $default = $config->get('database.default');
        if ($default === 'tenant' && $config->get('database.connections.tenant.driver') === 'tenant-guarded-pgsql') {
            // Packman validates its graph against the physical driver name during boot.
            $config->set('database.default', 'pgsql');
            try {
                $app->make(PluginInspector::class);
            } finally {
                $config->set('database.default', $default);
            }
        }
    }

    /**
     * Freeze AzGuard panels during boot without triggering tenant-guarded-pgsql scope checks,
     * then drop the boot-time StorageRegistry so runtime requests resolve the active tenant connection.
     */
    public static function freezePanelsWithoutTenantScope(Application $app): void
    {
        $config = $app->make('config');
        $default = $config->get('database.default');
        if ($default === 'tenant' && $config->get('database.connections.tenant.driver') === 'tenant-guarded-pgsql') {
            $config->set('database.default', 'pgsql');
            try {
                $app->make(PanelRegistry::class)->freeze();
            } finally {
                $config->set('database.default', $default);
                $app->forgetInstance(StorageRegistry::class);
            }
        }
    }

    public function panel(PanelBuilder $panel): PanelBuilder
    {
        $this->app->make(AzGuard::class)->sources()->register(DatabaseDynamicRoleSource::class);

        return $panel->for([CrmUserSubject::class, CrmApiKeySubject::class])
            ->resourcePrefix(false)
            ->tenants(TenantPolicy::required(ModelTenantDefinition::make(CrmAccountTenant::class, 'account'))
                ->requireMembership(FlexCrmTenantResolver::class))
            ->tenantResolvers([FlexCrmTenantResolver::class])->scopeResolvers([CompanyScopeResolver::class])
            ->consistency(Reads::Primary, StateRefresh::Check)
            ->fields(FieldTarget::RoleGrant, [Field::string('role_id')->rules(['uuid'])->inMeta()])
            ->fields(FieldTarget::PermissionGrant, [Field::string('role_id')->rules(['uuid'])->inMeta()])
            ->permissions([DatabaseSource::make()->storage('default')->dynamicPermissions()->decisionFields(
                roleGrant: ['role_id'], permissionGrant: ['role_id'],
            ), 'dynamic_roles'])
            ->grantConditions([ActiveRoleGrantCondition::class])
            ->restrictions([TariffEntitlementRestriction::class]);
    }

    /** The callback may build AzGuard visibility queries at transaction level zero. */
    public function withReadSnapshot(ConnectionInterface $db, string $permission, ?string $feature, bool $write, ?array $facts, Closure $work, bool $includeAliases = false): mixed
    {
        SixStageAccessPipeline::assertOutsideTransaction($db);
        $host = $this->app->make(FlexCrmAccessContext::class);

        return $this->app->make(TariffGatePort::class)->withinRequest(fn () => $host->within(function () use ($db, $host, $permission, $feature, $write, $facts, $work, $includeAliases): mixed {
            $host->assertAdmittedPermission($permission, $facts, $includeAliases);
            $host->verifyEntitlement($permission, $feature, $write);
            $storage = $this->app->make(StorageRegistry::class)->get('default');
            if ($storage->connection() !== $db) {
                throw FlexCrmAccessContext::inactive();
            }
            // Prime the matrix through AzGuard's own read-only session before permission-set cache lookups.
            $storage->readSession(Reads::Primary, self::getId())->snapshot(static fn (): null => null);
            SixStageAccessPipeline::assertOutsideTransaction($db);
            if ($write && $host->snapshot()['seat_state'] === 'frozen_over_quota') {
                throw new WireError('seat_frozen_over_quota', 403, 'The selected seat is frozen.');
            }
            $result = $work($host);
            if ($host->tariffApplies($permission) && !$host->featureEnabled($permission)) {
                throw new WireError('tariff_feature_disabled', 403, 'The selected plan or slot does not license this feature.');
            }

            return $result;
        }));
    }

    public function authorize(ConnectionInterface $db, string $permission, array $fields, ?string $feature, bool $write,
        ?array $facts, array $narrowing, bool $collection): PreparedAuthorization
    {
        return $this->withReadSnapshot($db, $permission, $feature, $write, $facts,
            function (FlexCrmAccessContext $host) use ($db, $permission, $fields, $facts, $narrowing, $collection, $write): PreparedAuthorization {
                $claims = $host->claims();
                $snapshot = $host->snapshot();
                if ($host->tariffApplies($permission) && !$host->featureEnabled($permission)) {
                    throw new WireError('tariff_feature_disabled', 403, 'The selected plan or slot does not license this feature.');
                }
                $permission = $host->storedGrantKey($permission, $facts);
                if ($permission === null || ($claims['agent_id'] !== null && $narrowing === [])) {
                    throw self::denied();
                }
                $grant = $snapshot['permissions'][$permission];
                $tenant = TenantRef::of('account', $claims['account_id']);
                $scope = AccessScope::in($tenant);
                $subject = SubjectRef::of($claims['principal_type'], $claims['principal_id']);
                $model = $claims['principal_type'] === 'user' ? new CrmUserSubject() : new CrmApiKeySubject();
                $model->forceFill(['id' => $subject->id()]);
                // The initializer already matched the admitted subject with its live active session and assignment.
                $model->exists = true;
                $resource = $this->resource($scope, $facts, $collection);
                $request = AccessRequest::for($subject, PermissionKey::of(self::getId(), $permission))
                    ->inScope($scope, $resource)->withSubjectModel($model)->onPrimary();
                $panel = $this->app->make(AzGuard::class)->panel(self::getId())->inTenant($tenant);
                $decisions = $this->app->make(BatchAuthorizationAdapter::class)->decide([$permission => $request], $panel->decideMany(...));
                if (!$decisions[$permission]->allowed() || $grant['effect'] !== 'allow') {
                    if ($host->tariffApplies($permission) && !$host->featureEnabled($permission)) {
                        throw new WireError('tariff_feature_disabled', 403, 'The selected plan or slot does not license this feature.');
                    }
                    throw self::denied();
                }
                $policy = $this->app->make(DualNarrowingPolicyCombiner::class)->intersect(
                    ResolvedFieldPolicy::resolve($fields, $grant['field_policy']), ...$narrowing,
                );

                $companies = match ($grant['data_scope']) {
                    'holding_all' => $snapshot['visible_companies'],
                    'holding_subtree' => $snapshot['subtree_companies'],
                    default => [$claims['company_id']],
                };

                return new PreparedAuthorization($db, $claims['account_id'], $claims['company_id'], $claims['actor_id'],
                    $claims['principal_type'], $claims['principal_id'], $claims['active_role_id'], $claims['active_role_slug'],
                    $snapshot['session_id'], $snapshot['assignment_id'], $snapshot['session_epoch'], $snapshot['role_revision'],
                    $snapshot['policy_epoch'], $snapshot['access_epoch'], $snapshot['org_scope_epoch'], $snapshot['hierarchy_epoch'],
                    $permission, $policy, $host->entitlementSnapshot()?->stale ?? false, $grant['data_scope'],
                    $snapshot['departments'][$permission] ?? [], $grant['condition'], $grant['stage_scope'], $companies, $write);
            }, includeAliases: true);
    }

    private function resource(AccessScope $scope, ?array $facts, bool $collection): ?object
    {
        if (!$collection && $facts === null) {
            return null;
        }

        return new class($scope, $facts ?? [], $collection) extends \stdClass implements ProvidesAccessScope {
            public function __construct(private readonly AccessScope $accessScope, array $facts, public readonly bool $collection)
            {
                unset($facts['collection'], $facts['accessScope']);
                foreach ($facts as $key => $value) {
                    $this->{$key} = $value;
                }
            }

            public function azguardScope(): AccessScope { return $this->accessScope; }
        };
    }

    private static function denied(): WireError
    {
        return new WireError('authorization_denied', 403, 'The requested operation is unavailable.');
    }
}
