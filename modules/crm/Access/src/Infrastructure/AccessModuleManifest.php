<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Access\Infrastructure;

use FlexCrm\Modules\Access\Application\Services\PermissionCatalogCompilationPass;
use FlexCrm\Modules\Access\Application\Services\TenantPermissionCatalogSynchronizer;
use FlexCrm\Modules\Access\Domain\Contracts\ActiveRoleSessionRepository;
use FlexCrm\Modules\Access\Domain\Contracts\EpochFenceRepository;
use FlexCrm\Modules\Access\Domain\Contracts\RoleAssignmentRepository;
use FlexCrm\Modules\Access\Domain\Contracts\RolePresetLineageRepository;
use FlexCrm\Modules\Access\Domain\Contracts\RoleRepository;
use FlexCrm\Modules\Access\Domain\Guards\AntiEscalationPolicyGuard;
use FlexCrm\Modules\Access\Domain\ValueObjects\CompiledPermissionCatalog;
use FlexCrm\Modules\Access\Infrastructure\AzGuard\AccessScopeQueryFilter;
use FlexCrm\Modules\Access\Infrastructure\AzGuard\ActorSubjectResolver;
use FlexCrm\Modules\Access\Infrastructure\AzGuard\AntiEscalationChangeParticipant;
use FlexCrm\Modules\Access\Infrastructure\AzGuard\AppSeatEntitlementRestriction;
use FlexCrm\Modules\Access\Infrastructure\AzGuard\CompiledPermissionCatalogSource;
use FlexCrm\Modules\Access\Infrastructure\AzGuard\EntityResourceScopeResolver;
use FlexCrm\Modules\Access\Infrastructure\AzGuard\EpochFenceReadGuard;
use FlexCrm\Modules\Access\Infrastructure\AzGuard\ExplainTraceAfterHook;
use FlexCrm\Modules\Access\Infrastructure\AzGuard\FourEpochCacheKeySaltProvider;
use FlexCrm\Modules\Access\Infrastructure\AzGuard\OrgLtreeAssignmentScopeEvaluator;
use FlexCrm\Modules\Access\Infrastructure\AzGuard\OverQuotaReadOnlyRestriction;
use FlexCrm\Modules\Access\Infrastructure\AzGuard\StageScopeGrantCondition;
use FlexCrm\Modules\Access\Infrastructure\AzGuard\TenantRoleAndGrantSource;
use FlexCrm\Modules\Access\Infrastructure\AzGuard\Tx0GuardBeforeHook;
use FlexCrm\Modules\Access\Infrastructure\Cache\RedisAuthzEpochCache;
use FlexCrm\Modules\Access\Infrastructure\Catalog\AccessControlPermissionContributor;
use FlexCrm\Modules\Access\Infrastructure\Catalog\WireInfrastructurePermissionContributor;
use FlexCrm\Modules\Access\Infrastructure\Console\CompileAccessCatalogCommand;
use FlexCrm\Modules\Access\Infrastructure\Persistence\PgActiveRoleSessionRepository;
use FlexCrm\Modules\Access\Infrastructure\Persistence\PgEpochFenceRepository;
use FlexCrm\Modules\Access\Infrastructure\Persistence\PgRoleAssignmentRepository;
use FlexCrm\Modules\Access\Infrastructure\Persistence\PgRolePresetLineageRepository;
use FlexCrm\Modules\Access\Infrastructure\Persistence\PgRoleRepository;
use FlexChassis\Wire\Client\WireClient;
use FlexChassis\Wire\Client\WireInTransactionException;
use FlexChassis\Wire\Signing\WireContext;
use FlexCrm\Sdk\ModuleManifest;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\DatabaseManager;
use Illuminate\Support\ServiceProvider;

/**
 * Declarative `Access` module manifest and AOT permission catalog composition (`ADR-N02`, `ADR-N17`).
 */
final class AccessModuleManifest extends ServiceProvider implements ModuleManifest
{
    public const string PERMISSION_CONTRIBUTOR_TAG = 'flexcrm.access.permission_contributors';

    public function __construct(mixed $app = null)
    {
        if ($app instanceof Application) {
            parent::__construct($app);
        }
    }

    public function register(): void
    {
        $this->app->singleton(self::class, static fn (): self => new self());
        $this->app->singleton(PermissionCatalogCompilationPass::class);
        $this->app->singleton(AccessControlPermissionContributor::class);
        $this->app->singleton(WireInfrastructurePermissionContributor::class);
        $this->app->tag(
            [
                AccessControlPermissionContributor::class,
                WireInfrastructurePermissionContributor::class,
            ],
            self::PERMISSION_CONTRIBUTOR_TAG,
        );

        $this->app->singleton(
            RolePresetLineageRepository::class,
            static fn (Application $c): RolePresetLineageRepository => new PgRolePresetLineageRepository(
                static fn (): ConnectionInterface => $c->make(DatabaseManager::class)->connection('tenant_direct'),
            ),
        );

        $tenantConnection = static fn (Application $c): \Closure => static fn (): ConnectionInterface => $c->make(DatabaseManager::class)->connection('tenant_direct');

        $this->app->singleton(
            RoleRepository::class,
            static fn (Application $c): RoleRepository => new PgRoleRepository($tenantConnection($c)),
        );
        $this->app->singleton(
            RoleAssignmentRepository::class,
            static fn (Application $c): RoleAssignmentRepository => new PgRoleAssignmentRepository($tenantConnection($c)),
        );
        $this->app->singleton(
            ActiveRoleSessionRepository::class,
            static fn (Application $c): ActiveRoleSessionRepository => new PgActiveRoleSessionRepository($tenantConnection($c)),
        );
        $this->app->singleton(
            EpochFenceRepository::class,
            static fn (Application $c): EpochFenceRepository => new PgEpochFenceRepository($tenantConnection($c)),
        );

        $this->app->singleton(AntiEscalationPolicyGuard::class);
        $this->app->singleton(TenantRoleAndGrantSource::class);
        $this->app->singleton(StageScopeGrantCondition::class);
        $this->app->singleton(AppSeatEntitlementRestriction::class, static fn (Application $c): AppSeatEntitlementRestriction => new AppSeatEntitlementRestriction(
            $c->make(CompiledPermissionCatalog::class),
        ));
        $this->app->singleton(OverQuotaReadOnlyRestriction::class);
        $this->app->singleton(OrgLtreeAssignmentScopeEvaluator::class);
        $this->app->singleton(EntityResourceScopeResolver::class);
        $this->app->singleton(FourEpochCacheKeySaltProvider::class, static fn (Application $c): FourEpochCacheKeySaltProvider => new FourEpochCacheKeySaltProvider(
            $c,
            $c->make(EpochFenceRepository::class),
        ));
        $this->app->singleton(EpochFenceReadGuard::class, static fn (Application $c): EpochFenceReadGuard => new EpochFenceReadGuard(
            $c->make(EpochFenceRepository::class),
        ));
        $this->app->singleton(AccessScopeQueryFilter::class);
        $this->app->singleton(Tx0GuardBeforeHook::class, static fn (Application $c): Tx0GuardBeforeHook => new Tx0GuardBeforeHook(
            static function () use ($c): int {
                $maxLevel = 0;
                foreach ($c->make(DatabaseManager::class)->getConnections() as $connection) {
                    $maxLevel = max($maxLevel, $connection->transactionLevel());
                }

                return $maxLevel;
            },
        ));
        $this->app->singleton(ExplainTraceAfterHook::class);
        $this->app->singleton(AntiEscalationChangeParticipant::class);
        $this->app->singleton(ActorSubjectResolver::class);
        $this->app->singleton(RedisAuthzEpochCache::class, static fn (Application $c): RedisAuthzEpochCache => new RedisAuthzEpochCache(
            redis: $c->make('redis')->connection('tenant'),
            wireClient: $c->bound(WireClient::class) ? $c->make(WireClient::class) : null,
            wireContextResolver: static fn (): ?WireContext => $c->bound(WireContext::class) ? $c->make(WireContext::class) : null,
            transactionGuard: static function () use ($c): void {
                foreach ($c->make(DatabaseManager::class)->getConnections() as $connection) {
                    if ($connection->transactionLevel() > 0) {
                        throw new WireInTransactionException();
                    }
                }
            },
        ));

        $this->app->singleton(TenantPermissionCatalogSynchronizer::class);

        $this->app->singleton(CompiledPermissionCatalogSource::class, static function (Application $c): CompiledPermissionCatalogSource {
            $cachePath = $c->basePath('bootstrap/cache/access_catalog.php');
            if (is_file($cachePath)) {
                return CompiledPermissionCatalogSource::fromPhpFile($cachePath);
            }

            /** @var list<\FlexCrm\Sdk\Access\PermissionCatalogContributor> $contributors */
            $contributors = [
                $c->make(AccessControlPermissionContributor::class),
                $c->make(WireInfrastructurePermissionContributor::class),
            ];
            $catalog = $c->make(PermissionCatalogCompilationPass::class)->compile($contributors, [
                'Access' => ['access', 'wire', 'webhooks'],
            ]);

            return new CompiledPermissionCatalogSource($catalog);
        });

        $this->app->singleton(
            CompiledPermissionCatalog::class,
            static fn (Application $c): CompiledPermissionCatalog => $c->make(CompiledPermissionCatalogSource::class)->catalog(),
        );
    }

    public function boot(): void
    {
        if ($this->app->runningInConsole()) {
            $this->commands([CompileAccessCatalogCommand::class]);
        }
    }

    public function moduleSlug(): string
    {
        return 'access';
    }

    public function cellId(): string
    {
        return 'crm';
    }

    public function composerPackage(): string
    {
        return 'flexcrm/mod-access';
    }

    public function ownedSchemas(): array
    {
        return ['access'];
    }

    public function operationClasses(): array
    {
        return [];
    }

    public function eventConsumers(): array
    {
        return [];
    }

    public function serviceProviderClass(): ?string
    {
        return AccessControlServiceProvider::class;
    }

    public function entityTypeContributors(): array
    {
        return [];
    }

    public function permissionCatalogContributors(): array
    {
        return [
            AccessControlPermissionContributor::class,
            WireInfrastructurePermissionContributor::class,
        ];
    }

    public function settingsContributors(): array
    {
        return [];
    }

    public function placements(): array
    {
        return [];
    }
}
