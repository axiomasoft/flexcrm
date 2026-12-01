<?php

declare(strict_types=1);

namespace FlexCrm\Modules\AccessControl\Infrastructure;

use AzGuard\AzGuardServiceProvider;
use FlexChassis\Kernel\Database\ScopedDatabasePort;
use FlexChassis\Kernel\Entitlements\LocalEntityCapPort;
use FlexCrm\Modules\AccessControl\Application\Ports\AccessAuthorityQueryPort;
use FlexCrm\Modules\AccessControl\Application\Ports\AccessCommandStorePort;
use FlexCrm\Modules\AccessControl\Application\Ports\AccessOutboxPort;
use FlexCrm\Modules\AccessControl\Application\Ports\ActiveRoleSessionRepositoryPort;
use FlexCrm\Modules\AccessControl\Application\Ports\AuditLogRepositoryPort;
use FlexCrm\Modules\AccessControl\Application\Ports\EpochFenceRevalidatorPort;
use FlexCrm\Modules\AccessControl\Application\Ports\ResourceAclRepositoryPort;
use FlexCrm\Modules\AccessControl\Application\Ports\RoleAssignmentRepositoryPort;
use FlexCrm\Modules\AccessControl\Application\Ports\RoleRepositoryPort;
use FlexCrm\Modules\AccessControl\Application\SixStageAccessPipeline;
use FlexCrm\Modules\AccessControl\Contracts\AccessPipelinePort;
use FlexCrm\Modules\AccessControl\Contracts\AuthorityWriteRootPort;
use FlexCrm\Modules\AccessControl\Contracts\DynamicPermissionRegistrarPort;
use FlexCrm\Modules\AccessControl\Contracts\FieldPolicyEnforcerPort;
use FlexCrm\Modules\AccessControl\Infrastructure\AzGuard\AzGuardCommandStoreAdapter;
use FlexCrm\Modules\AccessControl\Infrastructure\AzGuard\AzGuardJointAuthorityWriteRoot;
use FlexCrm\Modules\AccessControl\Infrastructure\AzGuard\FlexCrmAccessContext;
use FlexCrm\Modules\AccessControl\Infrastructure\AzGuard\Panels\FlexCrmAccessPanelProvider;
use FlexCrm\Modules\AccessControl\Infrastructure\AzGuard\TenantDynamicConnectionResolver;
use FlexCrm\Modules\AccessControl\Infrastructure\Fls\FieldPolicyEnforcer;
use FlexCrm\Modules\AccessControl\Infrastructure\Fls\FieldPolicySearchReadProjector;
use FlexCrm\Modules\AccessControl\Infrastructure\Outbox\OutboxAccessEventPublisher;
use FlexCrm\Modules\AccessControl\Infrastructure\Quotas\LocalEntityCapLimiter;
use FlexCrm\Modules\AccessControl\Infrastructure\Quotas\QuotaCounterReconciler;
use FlexCrm\Modules\AccessControl\Infrastructure\Quotas\RedisGcraRateLimiter;
use FlexCrm\Modules\AccessControl\Infrastructure\Repositories\PgAccessAuthorityRepository;
use FlexCrm\Modules\AccessControl\Infrastructure\Repositories\PgActiveRoleSessionRepository;
use FlexCrm\Modules\AccessControl\Infrastructure\Repositories\PgAuditLogRepository;
use FlexCrm\Modules\AccessControl\Infrastructure\Repositories\PgDynamicPermissionRegistrar;
use FlexCrm\Modules\AccessControl\Infrastructure\Repositories\PgEpochFenceRevalidator;
use FlexCrm\Modules\AccessControl\Infrastructure\Repositories\PgOrgMutationPolicy;
use FlexCrm\Modules\AccessControl\Infrastructure\Repositories\PgResourceAclRepository;
use FlexCrm\Modules\AccessControl\Infrastructure\Repositories\PgRoleAssignmentRepository;
use FlexCrm\Modules\AccessControl\Infrastructure\Repositories\PgRoleRepository;
use FlexCrm\Modules\AccessControl\Infrastructure\Seeders\SystemRoleCatalogSeeder;
use FlexCrm\Modules\AccessControl\Infrastructure\Wire\AccessWireEndpoint;
use FlexCrm\Modules\OrgStructure\Contracts\OrgMutationPolicyInterface;
use FlexCrm\Modules\OrgStructure\Contracts\Search\SearchReadProjectorPort;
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

        $app->scoped(FlexCrmAccessContext::class);
        $app->scoped(AuthorityWriteRootPort::class, AzGuardJointAuthorityWriteRoot::class);
        $app->bind(FieldPolicyEnforcerPort::class, FieldPolicyEnforcer::class);
        $app->bind(DynamicPermissionRegistrarPort::class, PgDynamicPermissionRegistrar::class);
        $app->scoped(SearchReadProjectorPort::class, FieldPolicySearchReadProjector::class);
        $app->bind(EpochFenceRevalidatorPort::class, PgEpochFenceRevalidator::class);
        $app->bind(AccessAuthorityQueryPort::class, PgAccessAuthorityRepository::class);
        $app->bind(ResourceAclRepositoryPort::class, PgResourceAclRepository::class);
        $app->bind(RoleRepositoryPort::class, PgRoleRepository::class);
        $app->bind(RoleAssignmentRepositoryPort::class, PgRoleAssignmentRepository::class);
        $app->bind(ActiveRoleSessionRepositoryPort::class, PgActiveRoleSessionRepository::class);
        $app->bind(AuditLogRepositoryPort::class, PgAuditLogRepository::class);
        $app->bind(AccessOutboxPort::class, OutboxAccessEventPublisher::class);
        $app->bind(AccessCommandStorePort::class, AzGuardCommandStoreAdapter::class);
        $app->bind(OrgMutationPolicyInterface::class, PgOrgMutationPolicy::class);

        $app->bind(AccessPipelinePort::class, static fn (Application $c): SixStageAccessPipeline => new SixStageAccessPipeline(
            $c->make(TenantDynamicConnectionResolver::class)->connection(...),
            (new FlexCrmAccessPanelProvider($c))->authorize(...),
            $c->make(FieldPolicyEnforcerPort::class),
            $c->make(ScopedDatabasePort::class),
            $c->make(EpochFenceRevalidatorPort::class),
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
