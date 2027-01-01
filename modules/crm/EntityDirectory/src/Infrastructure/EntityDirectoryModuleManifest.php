<?php

declare(strict_types=1);

namespace FlexCrm\Modules\EntityDirectory\Infrastructure;

use FlexCrm\Sdk\Access\PermissionScopes;
use Closure;
use Flex\Kernel\Database\TenantSqlTransaction;
use Flex\Kernel\Database\TransactionState;
use Flex\Kernel\Scope\ScopeContext;
use Flex\Runtime\TenantSqlGuard;
use FlexCrm\Modules\EntityDirectory\Application\Actions\LinkEntitiesAction;
use FlexCrm\Modules\EntityDirectory\Application\Actions\RegisterRuntimeEntityTypeAction;
use FlexCrm\Modules\EntityDirectory\Application\Actions\UnlinkEntitiesAction;
use FlexCrm\Modules\EntityDirectory\Application\Queries\ExistsBatchQuery;
use FlexCrm\Modules\EntityDirectory\Application\Queries\GetEntityDiscussionQuery;
use FlexCrm\Modules\EntityDirectory\Application\Queries\GetEntitySummaryQuery;
use FlexCrm\Modules\EntityDirectory\Application\Queries\GetSummaryBatchQuery;
use FlexCrm\Modules\EntityDirectory\Application\Queries\ListEntityFilesQuery;
use FlexCrm\Modules\EntityDirectory\Application\Queries\ListEntityRelationsQuery;
use FlexCrm\Modules\EntityDirectory\Application\Queries\ListEntityTypesQuery;
use FlexCrm\Modules\EntityDirectory\Application\Queries\ResolveAccessBatchQuery;
use FlexCrm\Modules\EntityDirectory\Application\Queries\SearchEntitiesQuery;
use FlexCrm\Modules\EntityDirectory\Application\Services\EntityAuthorityService;
use FlexCrm\Modules\EntityDirectory\Domain\Contracts\EntityAccessAdapter;
use FlexCrm\Modules\EntityDirectory\Domain\Contracts\EntityAccessAdapterRegistry;
use FlexCrm\Modules\EntityDirectory\Domain\Contracts\EntityRelationRepository;
use FlexCrm\Modules\EntityDirectory\Domain\Contracts\EntityTypeCatalogRepository;
use FlexCrm\Modules\EntityDirectory\Domain\Contracts\IdempotencyKeyStore;
use FlexCrm\Modules\EntityDirectory\Domain\Contracts\SearchReadProjector;
use FlexCrm\Modules\EntityDirectory\Domain\Services\EntityTypeRegistry;
use FlexCrm\Modules\EntityDirectory\Infrastructure\Outbox\EntityLifecycleOutboxPublisher;
use FlexCrm\Modules\EntityDirectory\Infrastructure\Persistence\PgEntityRelationRepository;
use FlexCrm\Modules\EntityDirectory\Infrastructure\Persistence\PgEntityTypeCatalogRepository;
use FlexCrm\Modules\EntityDirectory\Infrastructure\Persistence\PgIdempotencyKeyStore;
use FlexCrm\Modules\EntityDirectory\Infrastructure\Persistence\PgSearchReadProjector;
use FlexCrm\Modules\EntityDirectory\Presentation\Projection\EntitySummaryProjector;
use Flex\Sdk\Access\PermissionCatalogContributor;
use Flex\Sdk\Access\PermissionDefinition;
use Flex\Sdk\Entity\EntityTypeContributor;
use FlexCrm\Sdk\CellModuleManifest;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Database\Connection;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\DatabaseManager;
use Illuminate\Support\ServiceProvider;

/**
 * EntityDirectory module manifest + composition root (`flexcrm/mod-entity-directory`, schema `entities`).
 *
 * Owning modules contribute AOT entity types by tagging their EntityTypeContributor with
 * {@see self::ENTITY_TYPE_CONTRIBUTOR_TAG} and their EntityAccessAdapter with {@see self::ACCESS_ADAPTER_TAG};
 * EntityDirectory never reads foreign module tables (CF-10).
 */
final class EntityDirectoryModuleManifest extends ServiceProvider implements CellModuleManifest, PermissionCatalogContributor
{
    public const string ENTITY_TYPE_CONTRIBUTOR_TAG = 'flexcrm.entities.type_contributors';

    public const string ACCESS_ADAPTER_TAG = 'flexcrm.entities.access_adapters';

    private const string TENANT_CONNECTION = 'tenant';

    public function __construct(mixed $app = null)
    {
        if ($app instanceof Application) {
            parent::__construct($app);
        }
    }

    public function register(): void
    {
        $this->app->singleton(self::class, static fn (): self => new self());

        $tenant = static fn (Application $c): Closure => static fn (): ConnectionInterface => $c->make(DatabaseManager::class)->connection(self::TENANT_CONNECTION);
        $replica = static function (Application $c): ?ConnectionInterface {
            if (! $c->bound('config') || ! $c->bound(DatabaseManager::class)) {
                return null;
            }
            $config = $c->make('config');
            if (is_object($config) && method_exists($config, 'has') && $config->has('database.connections.tenant_read')) {
                return $c->make(DatabaseManager::class)->connection('tenant_read');
            }

            return null;
        };
        $scopeResolver = static fn (Application $c): Closure => static function () use ($c): ?ScopeContext {
            if ($c->bound(ScopeContext::class)) {
                $bound = $c->make(ScopeContext::class);
                if ($bound instanceof ScopeContext) {
                    return $bound;
                }
            }
            if ($c->bound(TenantSqlGuard::class) && $c->bound(DatabaseManager::class)) {
                $conn = $c->make(DatabaseManager::class)->connection(self::TENANT_CONNECTION);
                if ($conn instanceof Connection) {
                    $active = $c->make(TenantSqlGuard::class)->activeContextOrNull($conn);
                    if ($active instanceof ScopeContext) {
                        return $active;
                    }
                }
            }

            return null;
        };

        $this->app->singleton(EntityTypeCatalogRepository::class, static fn (Application $c): EntityTypeCatalogRepository => new PgEntityTypeCatalogRepository($tenant($c)));
        $this->app->singleton(EntityLifecycleOutboxPublisher::class, static fn (Application $c): EntityLifecycleOutboxPublisher => new EntityLifecycleOutboxPublisher($tenant($c)));
        $this->app->singleton(EntityRelationRepository::class, static fn (Application $c): EntityRelationRepository => new PgEntityRelationRepository(
            $tenant($c),
            $c->make(EntityLifecycleOutboxPublisher::class),
        ));
        $this->app->singleton(SearchReadProjector::class, static fn (Application $c): SearchReadProjector => new PgSearchReadProjector(
            $tenant($c),
            static fn (): ?ConnectionInterface => $replica($c),
            $scopeResolver($c),
        ));
        $this->app->singleton(IdempotencyKeyStore::class, static fn (Application $c): IdempotencyKeyStore => new PgIdempotencyKeyStore($tenant($c)));
        $this->app->singleton(EntitySummaryProjector::class, static fn (): EntitySummaryProjector => new EntitySummaryProjector());

        $this->app->singleton(EntityTypeRegistry::class, static function (Application $c): EntityTypeRegistry {
            /** @var iterable<EntityTypeContributor> $contributors */
            $contributors = $c->tagged(self::ENTITY_TYPE_CONTRIBUTOR_TAG);
            /** @var iterable<EntityAccessAdapter> $adapters */
            $adapters = $c->tagged(self::ACCESS_ADAPTER_TAG);

            return new EntityTypeRegistry($contributors, $c->make(EntityTypeCatalogRepository::class), $adapters);
        });
        $this->app->singleton(EntityAccessAdapterRegistry::class, static fn (Application $c): EntityAccessAdapterRegistry => $c->make(EntityTypeRegistry::class));
        $this->app->singleton(EntityAuthorityService::class, static fn (Application $c): EntityAuthorityService => new EntityAuthorityService(
            $c->make(EntityTypeRegistry::class),
            $c->make(EntityAccessAdapterRegistry::class),
        ));

        $this->app->singleton(SearchEntitiesQuery::class, static function (Application $c) use ($tenant, $scopeResolver): SearchEntitiesQuery {
            $resolveScope = $scopeResolver($c);
            $resolveConn = $tenant($c);
            $withinReadTx = static function (Closure $work) use ($resolveConn, $resolveScope): mixed {
                $scopeCtx = $resolveScope();
                $conn = $resolveConn();
                if ($scopeCtx instanceof ScopeContext && ! TransactionState::isOpen($conn)) {
                    return TenantSqlTransaction::readOnly($conn, $scopeCtx, static fn (): mixed => $work());
                }

                return $work();
            };

            return new SearchEntitiesQuery(
                $c->make(SearchReadProjector::class),
                $c->make(EntityAuthorityService::class),
                $c->make(EntityTypeRegistry::class),
                $withinReadTx,
            );
        });

        foreach ($this->operationClasses() as $operation) {
            if ($operation === SearchEntitiesQuery::class) {
                continue;
            }
            $this->app->singleton($operation);
        }
    }

    public function moduleSlug(): string
    {
        return 'entity-directory';
    }

    public function cellId(): string
    {
        return 'crm';
    }

    public function composerPackage(): string
    {
        return 'flexcrm/mod-entity-directory';
    }

    public function ownedSchemas(): array
    {
        return ['entities'];
    }

    public function operationClasses(): array
    {
        return [
            ListEntityTypesQuery::class,
            GetEntitySummaryQuery::class,
            GetEntityDiscussionQuery::class,
            ListEntityFilesQuery::class,
            ResolveAccessBatchQuery::class,
            ExistsBatchQuery::class,
            GetSummaryBatchQuery::class,
            SearchEntitiesQuery::class,
            ListEntityRelationsQuery::class,
            LinkEntitiesAction::class,
            UnlinkEntitiesAction::class,
            RegisterRuntimeEntityTypeAction::class,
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
                key: 'entities.type.view',
                domain: 'entities',
                title: 'View entity types',
                description: 'Allows listing AOT and runtime smart-process entity types.',
                supportedScopes: PermissionScopes::WORKSPACE,
            ),
            new PermissionDefinition(
                key: 'entities.type.manage',
                domain: 'entities',
                title: 'Register runtime entity types',
                description: 'Allows registering runtime sp.<slug> entity types (catalog rows, zero DDL).',
                supportedScopes: PermissionScopes::WORKSPACE,
                sensitive: true,
            ),
            new PermissionDefinition(
                key: 'entities.record.view',
                domain: 'entities',
                title: 'Search entities',
                description: 'Allows global entity search filtered by the EntityAuthority.',
                supportedScopes: PermissionScopes::WORKSPACE,
            ),
            new PermissionDefinition(
                key: 'entities.relation.view',
                domain: 'entities',
                title: 'View entity relations',
                description: 'Allows listing relations whose both ends are visible.',
                supportedScopes: PermissionScopes::WORKSPACE,
            ),
            new PermissionDefinition(
                key: 'entities.relation.link',
                domain: 'entities',
                title: 'Link and unlink entities',
                description: 'Allows creating and archiving relations between visible entities.',
                supportedScopes: PermissionScopes::WORKSPACE,
            ),
            new PermissionDefinition(
                key: 'wire.entities.resolve_access',
                domain: 'wire',
                title: 'EntityAuthority resolve_access_batch',
                description: 'Service permission for cross-cell batched entity access resolution.',
                supportedScopes: ['account'],
            ),
            new PermissionDefinition(
                key: 'wire.entities.get_summary',
                domain: 'wire',
                title: 'EntityAuthority get_summary_batch',
                description: 'Service permission for cross-cell batched entity preview cards.',
                supportedScopes: ['account'],
            ),
            new PermissionDefinition(
                key: 'wire.entities.exists',
                domain: 'wire',
                title: 'EntityAuthority exists_batch',
                description: 'Service permission reserved for integrity and 152-FZ erasure workers.',
                supportedScopes: ['account'],
                sensitive: true,
            ),
        ];
    }

    public function rolePresetGrants(): array
    {
        return [];
    }

    public function homeApp(): ?string { return $this->cellId(); }
    public function slotContributions(): array { return []; }
    public function adminAssets(): array { return []; }
}
