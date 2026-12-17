<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Access\Infrastructure;

use AzGuard\AzGuardServiceProvider;
use FlexChassis\Kernel\Database\ScopedDatabasePort;
use FlexChassis\Kernel\Entitlements\LocalEntityCapPort;
use FlexCrm\Modules\Access\Application\Ports\AccessAuthorityQuery;
use FlexCrm\Modules\Access\Application\Ports\AccessCommandStore;
use FlexCrm\Modules\Access\Application\Ports\AccessOutbox;
use FlexCrm\Modules\Access\Application\Ports\ActiveRoleSessionRepository;
use FlexCrm\Modules\Access\Application\Ports\AuditLogRepository;
use FlexCrm\Modules\Access\Application\Ports\EpochFenceRevalidator;
use FlexCrm\Modules\Access\Application\Ports\ResourceAclRepository;
use FlexCrm\Modules\Access\Application\Ports\RoleAssignmentRepository;
use FlexCrm\Modules\Access\Application\Ports\RoleRepository;
use FlexCrm\Modules\Access\Application\Queries\DepartmentImpactQuery;
use FlexCrm\Modules\Access\Application\SixStageAccessPipeline;
use FlexCrm\Modules\Access\Contracts\AccessPipeline;
use FlexCrm\Modules\Access\Contracts\AuthorityWriteRoot;
use FlexCrm\Modules\Access\Contracts\DynamicPermissionRegistrar;
use FlexCrm\Modules\Access\Contracts\FieldPolicyEnforcer as FieldPolicyEnforcerApi;
use FlexCrm\Modules\Access\Infrastructure\AzGuard\AzGuardCommandStoreAdapter;
use FlexCrm\Modules\Access\Infrastructure\AzGuard\AzGuardJointAuthorityWriteRoot;
use FlexCrm\Modules\Access\Infrastructure\AzGuard\FlexCrmAccessContext;
use FlexCrm\Modules\Access\Infrastructure\AzGuard\PreResolvedOrgScopeCompiler;
use FlexCrm\Modules\Access\Infrastructure\AzGuard\Panels\FlexCrmAccessPanelProvider;
use FlexCrm\Modules\Access\Infrastructure\AzGuard\TenantDynamicConnectionResolver;
use FlexCrm\Modules\Access\Infrastructure\Fls\FieldPolicyEnforcer;
use FlexCrm\Modules\Access\Contracts\SearchFieldGuard;
use FlexCrm\Modules\Access\Infrastructure\Fls\AntiOracleQueryAstGuard;
use FlexCrm\Modules\Access\Infrastructure\Fls\DepartmentAdmissionAdapter;
use FlexCrm\Modules\Access\Infrastructure\Fls\MemberAuthorityAdapter;
use FlexCrm\Modules\Organization\Contracts\MemberAuthority;
use FlexCrm\Modules\Access\Infrastructure\Fls\FieldPolicySearchReadProjector;
use FlexCrm\Modules\Access\Infrastructure\Outbox\OutboxAccessEventPublisher;
use FlexCrm\Modules\Access\Infrastructure\Quotas\LocalEntityCapLimiter;
use FlexCrm\Modules\Access\Infrastructure\Quotas\QuotaCounterReconciler;
use FlexCrm\Modules\Access\Infrastructure\Quotas\RedisGcraRateLimiter;
use FlexCrm\Modules\Access\Infrastructure\Repositories\PgAccessAuthorityRepository;
use FlexCrm\Modules\Access\Infrastructure\Repositories\PgActiveRoleSessionRepository;
use FlexCrm\Modules\Access\Infrastructure\Repositories\PgAuditLogRepository;
use FlexCrm\Modules\Access\Infrastructure\Repositories\PgDynamicPermissionRegistrar;
use FlexCrm\Modules\Access\Infrastructure\Repositories\PgEpochFenceRevalidator;
use FlexCrm\Modules\Access\Infrastructure\Repositories\PgOrgMutationPolicy;
use FlexCrm\Modules\Access\Infrastructure\Repositories\PgResourceAclRepository;
use FlexCrm\Modules\Access\Infrastructure\Repositories\PgRoleAssignmentRepository;
use FlexCrm\Modules\Access\Infrastructure\Repositories\PgRoleRepository;
use FlexCrm\Modules\Access\Infrastructure\Seeders\SystemRoleCatalogSeeder;
use FlexCrm\Modules\Access\Infrastructure\Wire\AccessWireEndpoint;
use FlexCrm\Modules\Organization\Contracts\DepartmentAdmission;
use FlexCrm\Modules\Organization\Contracts\OrgMutationPolicy;
use FlexCrm\Modules\Organization\Contracts\Search\SearchReadProjector;
use Illuminate\Database\DatabaseManager;
use Illuminate\Foundation\Application;
use Illuminate\Http\Request;
use Tenant\Data\Context\Selection;

final class AccessControlBindings
{
    public static function register(Application $app): void
    {
        $app->register(AzGuardServiceProvider::class)->booting(
            static fn () => FlexCrmAccessPanelProvider::compileExtensions($app),
        );
        $app->booted(static fn () => FlexCrmAccessPanelProvider::freezePanelsWithoutTenantScope($app));

        $app->scoped(FlexCrmAccessContext::class);
        $app->scoped(PreResolvedOrgScopeCompiler::class);
        $app->scoped(AuthorityWriteRoot::class, AzGuardJointAuthorityWriteRoot::class);
        $app->bind(FieldPolicyEnforcerApi::class, FieldPolicyEnforcer::class);
        $app->bind(SearchFieldGuard::class, AntiOracleQueryAstGuard::class);
        $app->bind(DynamicPermissionRegistrar::class, PgDynamicPermissionRegistrar::class);
        $app->scoped(DepartmentImpactQuery::class);
        $app->scoped(DepartmentAdmission::class, DepartmentAdmissionAdapter::class);
        $app->scoped(MemberAuthority::class, MemberAuthorityAdapter::class);
        $app->scoped(SearchReadProjector::class, FieldPolicySearchReadProjector::class);
        $app->bind(EpochFenceRevalidator::class, PgEpochFenceRevalidator::class);
        $app->bind(AccessAuthorityQuery::class, PgAccessAuthorityRepository::class);
        $app->bind(ResourceAclRepository::class, PgResourceAclRepository::class);
        $app->bind(RoleRepository::class, PgRoleRepository::class);
        $app->bind(RoleAssignmentRepository::class, PgRoleAssignmentRepository::class);
        $app->bind(ActiveRoleSessionRepository::class, PgActiveRoleSessionRepository::class);
        $app->bind(AuditLogRepository::class, PgAuditLogRepository::class);
        $app->bind(AccessOutbox::class, OutboxAccessEventPublisher::class);
        $app->bind(AccessCommandStore::class, AzGuardCommandStoreAdapter::class);
        $app->bind(OrgMutationPolicy::class, PgOrgMutationPolicy::class);

        $app->bind(AccessPipeline::class, static fn (Application $c): SixStageAccessPipeline => new SixStageAccessPipeline(
            $c->make(TenantDynamicConnectionResolver::class)->connection(...),
            (new FlexCrmAccessPanelProvider($c))->authorize(...),
            $c->make(FieldPolicyEnforcerApi::class),
            $c->make(ScopedDatabasePort::class),
            $c->make(EpochFenceRevalidator::class),
        ));

        $app->bindIf(LocalEntityCapPort::class, LocalEntityCapLimiter::class);
        $app->singleton(QuotaCounterReconciler::class);
        $app->singleton(RedisGcraRateLimiter::class, static fn (Application $c): RedisGcraRateLimiter =>
            new RedisGcraRateLimiter($c->make('redis')->connection('central'), $c->make(DatabaseManager::class)));
        $app->bind(SystemRoleCatalogSeeder::class, static fn (Application $c): SystemRoleCatalogSeeder =>
            new SystemRoleCatalogSeeder($c->make(DatabaseManager::class)->connection('tenant_direct')));

        $app->bindIf('crm.tenancy.http_admission', static fn () =>
            static fn (Request $request) => $request->attributes->get(Selection::class));
        $app->extend('crm.tenancy.http_admission', static fn (callable $admit, Application $c): callable =>
            static fn (Request $request) => AccessWireEndpoint::matches($request)
                ? $c->make(AccessWireEndpoint::class)->admit($request)
                : $admit($request));
    }
}
