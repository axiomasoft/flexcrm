<?php

declare(strict_types=1);

namespace FlexCrm\Modules\SavedViews\Infrastructure;

use Closure;
use FlexChassis\Kernel\Scope\ScopeContext;
use FlexChassis\Runtime\TenantSqlGuard;
use FlexCrm\Modules\Access\Contracts\AccessPipeline;
use FlexCrm\Modules\SavedViews\Application\Actions\CreateSavedViewAction;
use FlexCrm\Modules\SavedViews\Application\Actions\DeleteSavedViewAction;
use FlexCrm\Modules\SavedViews\Application\Actions\ShareSavedViewAction;
use FlexCrm\Modules\SavedViews\Application\Actions\UpdateSavedViewAction;
use FlexCrm\Modules\SavedViews\Application\Queries\ExecuteSavedViewQuery;
use FlexCrm\Modules\SavedViews\Application\Queries\GetSavedViewQuery;
use FlexCrm\Modules\SavedViews\Application\Queries\ListSavedViewsQuery;
use FlexCrm\Modules\SavedViews\Application\Services\SavedViewExecutionService;
use FlexCrm\Modules\SavedViews\Application\Services\WakeupEngineService;
use FlexCrm\Modules\SavedViews\Domain\Contracts\EntityFieldCatalog;
use FlexCrm\Modules\SavedViews\Domain\Contracts\FieldPolicyResolver;
use FlexCrm\Modules\SavedViews\Domain\Contracts\FilterAstCompiler;
use FlexCrm\Modules\SavedViews\Domain\Contracts\SavedViewExecutorRegistry;
use FlexCrm\Modules\SavedViews\Domain\Contracts\SavedViewRepository;
use FlexCrm\Modules\SavedViews\Domain\Contracts\SavedViewShareRepository;
use FlexCrm\Modules\SavedViews\Domain\Contracts\TransactionBoundaryGuard;
use FlexCrm\Modules\SavedViews\Domain\Contracts\WakeupDispatcher;
use FlexCrm\Modules\SavedViews\Domain\Contracts\WakeupTransport;
use FlexCrm\Modules\SavedViews\Domain\Services\ViewAstFlsSanitizer;
use FlexCrm\Modules\SavedViews\Infrastructure\Persistence\InMemoryEntityFieldCatalog;
use FlexCrm\Modules\SavedViews\Infrastructure\Persistence\InMemorySavedViewExecutorRegistry;
use FlexCrm\Modules\SavedViews\Infrastructure\Persistence\PgSavedViewRepository;
use FlexCrm\Modules\SavedViews\Infrastructure\Persistence\PgSavedViewShareRepository;
use FlexCrm\Modules\SavedViews\Infrastructure\Security\AccessFieldPolicyResolver;
use FlexCrm\Modules\SavedViews\Infrastructure\Security\ExternalIoTransactionBoundaryGuard;
use FlexCrm\Modules\SavedViews\Infrastructure\Sql\PgFilterAstCompiler;
use FlexCrm\Modules\SavedViews\Infrastructure\Wakeup\OutboxRedisWakeupTransport;
use FlexCrm\Sdk\Access\PermissionCatalogContributor;
use FlexCrm\Sdk\Access\PermissionDefinition;
use FlexCrm\Sdk\ModuleManifest;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Database\Connection;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\DatabaseManager;
use Illuminate\Support\ServiceProvider;

/**
 * Declarative `SavedViews` module manifest and ServiceProvider (`views` schema + universal `WakeupEngine`).
 */
final class SavedViewsModuleManifest extends ServiceProvider implements ModuleManifest, PermissionCatalogContributor
{
    public const string WAKEUP_HANDLERS_TAG = 'flexcrm.wakeup.handlers';

    public const string EXECUTORS_TAG = 'flexcrm.saved_views.executors';

    public function __construct(mixed $app = null)
    {
        if ($app instanceof Application) {
            parent::__construct($app);
        }
    }

    public function register(): void
    {
        $this->app->singleton(self::class, static fn (): self => new self());

        $scopeResolver = static fn (Application $c): Closure => static function () use ($c): ?ScopeContext {
            if ($c->bound(ScopeContext::class)) {
                $bound = $c->make(ScopeContext::class);
                if ($bound instanceof ScopeContext) {
                    return $bound;
                }
            }

            if ($c->bound(TenantSqlGuard::class) && $c->bound(DatabaseManager::class)) {
                $conn = $c->make(DatabaseManager::class)->connection('tenant');
                if ($conn instanceof Connection) {
                    return $c->make(TenantSqlGuard::class)->activeContextOrNull($conn);
                }
            }

            return null;
        };

        $dbResolver = static fn (Application $c): Closure => static fn (): ConnectionInterface => $c->make(DatabaseManager::class)->connection('tenant');

        $this->app->singleton(SavedViewRepository::class, static fn (Application $c): SavedViewRepository => new PgSavedViewRepository(
            db: $dbResolver($c),
            scopeResolver: $scopeResolver($c),
        ));

        $this->app->singleton(SavedViewShareRepository::class, static fn (Application $c): SavedViewShareRepository => new PgSavedViewShareRepository(
            db: $dbResolver($c),
            scopeResolver: $scopeResolver($c),
        ));

        $this->app->singleton(InMemoryEntityFieldCatalog::class);
        $this->app->alias(InMemoryEntityFieldCatalog::class, EntityFieldCatalog::class);

        $this->app->singleton(SavedViewExecutorRegistry::class, static fn (Application $c): SavedViewExecutorRegistry => new InMemorySavedViewExecutorRegistry(
            $c->tagged(self::EXECUTORS_TAG),
        ));

        $this->app->singleton(FieldPolicyResolver::class, static fn (Application $c): FieldPolicyResolver => new AccessFieldPolicyResolver(
            static fn (): ?AccessPipeline => $c->bound(AccessPipeline::class) ? $c->make(AccessPipeline::class) : null,
        ));

        $this->app->singleton(ViewAstFlsSanitizer::class);
        $this->app->singleton(FilterAstCompiler::class, PgFilterAstCompiler::class);
        $this->app->singleton(SavedViewExecutionService::class);

        $this->app->singleton(TransactionBoundaryGuard::class, static fn (Application $c): TransactionBoundaryGuard => new ExternalIoTransactionBoundaryGuard(
            static fn (): ?ConnectionInterface => $c->bound(DatabaseManager::class)
                ? $c->make(DatabaseManager::class)->connection('tenant')
                : null,
        ));

        $this->app->singleton(WakeupTransport::class, static fn (Application $c): WakeupTransport => new OutboxRedisWakeupTransport(
            redis: static fn (): object => $c->make('redis')->connection('tenant'),
            dbConnectionGuard: static fn (): ?ConnectionInterface => $c->bound(DatabaseManager::class)
                ? $c->make(DatabaseManager::class)->connection('tenant')
                : null,
        ));

        $this->app->singleton(WakeupDispatcher::class, static fn (Application $c): WakeupDispatcher => new WakeupEngineService(
            transport: $c->make(WakeupTransport::class),
            txGuard: $c->make(TransactionBoundaryGuard::class),
            handlers: $c->tagged(self::WAKEUP_HANDLERS_TAG),
        ));

        $this->app->singleton(CreateSavedViewAction::class);
        $this->app->singleton(UpdateSavedViewAction::class);
        $this->app->singleton(DeleteSavedViewAction::class);
        $this->app->singleton(ShareSavedViewAction::class);
        $this->app->singleton(ListSavedViewsQuery::class);
        $this->app->singleton(GetSavedViewQuery::class);
        $this->app->singleton(ExecuteSavedViewQuery::class);
    }

    public function boot(TenantSqlGuard $sql): void
    {
        foreach (['saved_views', 'saved_view_shares', 'saved_view_pins'] as $table) {
            foreach (['tenant', 'tenant_queue'] as $connection) {
                $sql->register($connection, 'views', $table, 'company_id');
            }
        }
    }

    public function moduleSlug(): string
    {
        return 'saved-views';
    }

    public function cellId(): string
    {
        return 'crm';
    }

    public function composerPackage(): string
    {
        return 'flexcrm/mod-saved-views';
    }

    public function ownedSchemas(): array
    {
        return ['views'];
    }

    public function operationClasses(): array
    {
        return [
            ListSavedViewsQuery::class,
            GetSavedViewQuery::class,
            ExecuteSavedViewQuery::class,
            CreateSavedViewAction::class,
            UpdateSavedViewAction::class,
            DeleteSavedViewAction::class,
            ShareSavedViewAction::class,
        ];
    }

    public function eventConsumers(): array
    {
        return [];
    }

    public function serviceProviderClass(): ?string
    {
        return self::class;
    }

    public function entityTypeContributors(): array
    {
        return [];
    }

    public function permissionCatalogContributors(): array
    {
        return [self::class];
    }

    public function settingsContributors(): array
    {
        return [];
    }

    public function placements(): array
    {
        return [];
    }

    public function permissions(): array
    {
        return [
            new PermissionDefinition(
                key: 'views.view.read',
                domain: 'views',
                title: 'Read saved views',
                description: 'Allows listing and reading private and shared saved views.',
            ),
            new PermissionDefinition(
                key: 'views.view.execute',
                domain: 'views',
                title: 'Execute saved views',
                description: 'Allows executing saved view queries with FLS anti-oracle enforcement.',
            ),
            new PermissionDefinition(
                key: 'views.view.create',
                domain: 'views',
                title: 'Create saved views',
                description: 'Allows creating private or shared saved views.',
            ),
            new PermissionDefinition(
                key: 'views.view.edit',
                domain: 'views',
                title: 'Edit and share saved views',
                description: 'Allows updating saved views and managing share grants.',
            ),
            new PermissionDefinition(
                key: 'views.view.delete',
                domain: 'views',
                title: 'Delete saved views',
                description: 'Allows permanently deleting owned saved views.',
                sensitive: true,
            ),
        ];
    }

    public function rolePresetGrants(): array
    {
        return [];
    }
}
