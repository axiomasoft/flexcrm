<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Access;

use FlexCrm\Modules\Access\Application\Services\PermissionCatalogCompilationPass;
use FlexCrm\Modules\Access\Application\Services\TenantPermissionCatalogSynchronizer;
use FlexCrm\Modules\Access\Domain\Contracts\RolePresetLineageRepository;
use FlexCrm\Modules\Access\Domain\ValueObjects\CompiledPermissionCatalog;
use FlexCrm\Modules\Access\Infrastructure\AccessControlServiceProvider;
use FlexCrm\Modules\Access\Infrastructure\AzGuard\CompiledPermissionCatalogSource;
use FlexCrm\Modules\Access\Infrastructure\Catalog\AccessControlPermissionContributor;
use FlexCrm\Modules\Access\Infrastructure\Catalog\WireInfrastructurePermissionContributor;
use FlexCrm\Modules\Access\Infrastructure\Console\CompileAccessCatalogCommand;
use FlexCrm\Modules\Access\Infrastructure\Persistence\PgRolePresetLineageRepository;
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
