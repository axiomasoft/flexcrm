<?php

declare(strict_types=1);

namespace FlexCrm\Modules\SavedViews\Infrastructure;

use FlexCrm\Sdk\Access\PermissionScopes;
use Closure;
use Flex\Kernel\Database\ScopedDatabasePort;
use Flex\Kernel\Problem\DomainProblem;
use Flex\Kernel\Problem\ProblemCategory;
use Flex\Kernel\Scope\ScopeContext;
use Flex\Runtime\TenantSqlGuard;
use Flex\Wire\WireError;
use FlexCrm\Modules\Access\Contracts\AccessPipeline;
use FlexCrm\Modules\Access\Contracts\FieldPolicyMode;
use FlexCrm\Modules\SavedViews\Application\Actions\CreateSavedViewAction;
use FlexCrm\Modules\SavedViews\Application\Actions\DeleteSavedViewAction;
use FlexCrm\Modules\SavedViews\Application\Actions\ShareSavedViewAction;
use FlexCrm\Modules\SavedViews\Application\Actions\UpdateSavedViewAction;
use FlexCrm\Modules\SavedViews\Application\Queries\ExecuteSavedViewQuery;
use FlexCrm\Modules\SavedViews\Application\Queries\GetSavedViewQuery;
use FlexCrm\Modules\SavedViews\Application\Queries\ListSavedViewsQuery;
use FlexCrm\Modules\SavedViews\Application\Services\SavedViewExecutionService;
use FlexCrm\Modules\SavedViews\Application\Services\WakeupEngineService;
use FlexCrm\Modules\SavedViews\Domain\Contracts\CompiledFilterQuery;
use FlexCrm\Modules\SavedViews\Domain\Contracts\CursorPage;
use FlexCrm\Modules\SavedViews\Domain\Contracts\EntityFieldCatalog;
use FlexCrm\Modules\SavedViews\Domain\Contracts\FieldPolicyResolver;
use FlexCrm\Modules\SavedViews\Domain\Contracts\FilterAstCompiler;
use FlexCrm\Modules\SavedViews\Domain\Contracts\SavedViewEntityExecutor;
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
use FlexCrm\Modules\SavedViews\Infrastructure\Security\ExternalIoTransactionBoundaryGuard;
use FlexCrm\Modules\SavedViews\Infrastructure\Sql\PgFilterAstCompiler;
use FlexCrm\Modules\SavedViews\Infrastructure\Wakeup\OutboxRedisWakeupTransport;
use FlexCrm\Modules\SavedViews\Presentation\Http\SavedViewsEndpointCatalog;
use Flex\Sdk\Access\FieldAccessMode;
use Flex\Sdk\Access\PermissionCatalogContributor;
use Flex\Sdk\Access\PermissionDefinition;
use Flex\Sdk\Entity\EntityTypeKey;
use FlexCrm\Sdk\CellModuleManifest;
use Flex\Sdk\Operations\OperationContext;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Database\Connection;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\DatabaseManager;
use Illuminate\Routing\Router;
use Illuminate\Support\ServiceProvider;

/**
 * Declarative `SavedViews` module manifest and ServiceProvider (`views` schema + universal `WakeupEngine`).
 */
final class SavedViewsModuleManifest extends ServiceProvider implements CellModuleManifest, PermissionCatalogContributor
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
        $portResolver = static fn (Application $c): Closure => static fn (): ?ScopedDatabasePort => $c->bound(ScopedDatabasePort::class)
            ? $c->make(ScopedDatabasePort::class)
            : null;

        $this->app->singleton(SavedViewRepository::class, static function (Application $c) use ($dbResolver, $scopeResolver, $portResolver): SavedViewRepository {
            $inner = new PgSavedViewRepository(
                db: $dbResolver($c),
                scopeResolver: $scopeResolver($c),
            );

            return new class($inner, $portResolver($c)) implements SavedViewRepository {
                /** @param Closure(): ?ScopedDatabasePort $portResolver */
                public function __construct(
                    private readonly PgSavedViewRepository $inner,
                    private readonly Closure $portResolver,
                ) {}

                public function findById(string $viewId): ?array
                {
                    return $this->inScope(fn (): ?array => $this->inner->findById($viewId));
                }

                public function listVisible(?EntityTypeKey $entityType = null, ?string $afterId = null, int $limit = 50): array
                {
                    return $this->inScope(fn (): array => $this->inner->listVisible($entityType, $afterId, $limit));
                }

                public function insert(array $view): array
                {
                    return $this->inScope(fn (): array => $this->inner->insert($view));
                }

                public function updateWithOcc(array $view, int $expectedVersion): array
                {
                    return $this->inScope(fn (): array => $this->inner->updateWithOcc($view, $expectedVersion));
                }

                public function delete(string $viewId): bool
                {
                    return $this->inScope(fn (): bool => $this->inner->delete($viewId));
                }

                /**
                 * @template T
                 * @param Closure(): T $work
                 * @return T
                 */
                private function inScope(Closure $work): mixed
                {
                    $port = ($this->portResolver)();
                    if ($port instanceof ScopedDatabasePort && ! $port->isActive()) {
                        return $port->run($work);
                    }

                    return $work();
                }
            };
        });

        $this->app->singleton(SavedViewShareRepository::class, static function (Application $c) use ($dbResolver, $scopeResolver, $portResolver): SavedViewShareRepository {
            $inner = new PgSavedViewShareRepository(
                db: $dbResolver($c),
                scopeResolver: $scopeResolver($c),
            );

            return new class($inner, $portResolver($c)) implements SavedViewShareRepository {
                /** @param Closure(): ?ScopedDatabasePort $portResolver */
                public function __construct(
                    private readonly PgSavedViewShareRepository $inner,
                    private readonly Closure $portResolver,
                ) {}

                public function findByViewId(string $savedViewId): array
                {
                    return $this->inScope(fn (): array => $this->inner->findByViewId($savedViewId));
                }

                public function replaceShares(string $savedViewId, string $companyId, array $shares): array
                {
                    return $this->inScope(fn (): array => $this->inner->replaceShares($savedViewId, $companyId, $shares));
                }

                /**
                 * @template T
                 * @param Closure(): T $work
                 * @return T
                 */
                private function inScope(Closure $work): mixed
                {
                    $port = ($this->portResolver)();
                    if ($port instanceof ScopedDatabasePort && ! $port->isActive()) {
                        return $port->run($work);
                    }

                    return $work();
                }
            };
        });

        $this->app->singleton(InMemoryEntityFieldCatalog::class, static fn (): InMemoryEntityFieldCatalog => new InMemoryEntityFieldCatalog());
        $this->app->alias(InMemoryEntityFieldCatalog::class, EntityFieldCatalog::class);

        $this->app->singleton(SavedViewExecutorRegistry::class, static function (Application $c) use ($portResolver): SavedViewExecutorRegistry {
            $inner = new InMemorySavedViewExecutorRegistry(
                $c->tagged(self::EXECUTORS_TAG),
            );

            return new class($inner, $portResolver($c)) implements SavedViewExecutorRegistry {
                /** @param Closure(): ?ScopedDatabasePort $portResolver */
                public function __construct(
                    private readonly InMemorySavedViewExecutorRegistry $inner,
                    private readonly Closure $portResolver,
                ) {}

                public function register(SavedViewEntityExecutor $executor): void
                {
                    $this->inner->register($executor);
                }

                public function resolve(EntityTypeKey $entityType): SavedViewEntityExecutor
                {
                    $executor = $this->inner->resolve($entityType);
                    $portResolver = $this->portResolver;

                    return new class($executor, $portResolver) implements SavedViewEntityExecutor {
                        /** @param Closure(): ?ScopedDatabasePort $portResolver */
                        public function __construct(
                            private readonly SavedViewEntityExecutor $inner,
                            private readonly Closure $portResolver,
                        ) {}

                        public function supports(EntityTypeKey $entityType): bool
                        {
                            return $this->inner->supports($entityType);
                        }

                        public function execute(
                            EntityTypeKey $entityType,
                            CompiledFilterQuery $compiledQuery,
                            CursorPage $page,
                            OperationContext $ctx,
                        ): array {
                            $port = ($this->portResolver)();
                            if ($port instanceof ScopedDatabasePort && ! $port->isActive()) {
                                /** @var array{rows: list<array<string, mixed>>, next_cursor: ?string} */
                                return $port->run(fn (): array => $this->inner->execute($entityType, $compiledQuery, $page, $ctx));
                            }

                            return $this->inner->execute($entityType, $compiledQuery, $page, $ctx);
                        }
                    };
                }
            };
        });

        $this->app->singleton(FieldPolicyResolver::class, static fn (Application $c): FieldPolicyResolver => new class(
            static fn (): ?AccessPipeline => $c->bound(AccessPipeline::class) ? $c->make(AccessPipeline::class) : null,
        ) implements FieldPolicyResolver {
            /** @param Closure(): ?AccessPipeline $pipelineResolver */
            public function __construct(
                private readonly Closure $pipelineResolver,
            ) {}

            public function resolveModes(EntityTypeKey $entityType, array $fields, OperationContext $ctx): array
            {
                $pipeline = ($this->pipelineResolver)();
                if (! $pipeline instanceof AccessPipeline) {
                    return array_fill_keys($fields, FieldAccessMode::HIDDEN);
                }

                $candidates = str_starts_with($entityType->value, 'sales.')
                    ? ['crm.'.substr($entityType->value, 6).'.view', $entityType->value.'.view']
                    : [$entityType->value.'.view'];

                /** @var list<array<string, FieldAccessMode>> $resolvedMaps */
                $resolvedMaps = [];
                $lastDenied = null;

                foreach ($candidates as $permission) {
                    try {
                        $grant = $pipeline->prepare($permission, $fields, collection: true);
                        $map = [];
                        foreach ($fields as $field) {
                            $map[$field] = match ($grant->fields->mode($field)) {
                                FieldPolicyMode::ReadWrite => FieldAccessMode::EDITABLE,
                                FieldPolicyMode::ReadOnly => FieldAccessMode::READ_ONLY,
                                FieldPolicyMode::Masked => FieldAccessMode::MASKED,
                                FieldPolicyMode::Hidden => FieldAccessMode::HIDDEN,
                            };
                        }
                        $resolvedMaps[] = $map;
                    } catch (WireError $error) {
                        if ($error->status === 403 && $error->errorCode === 'authorization_denied') {
                            $lastDenied = $error;

                            continue;
                        }
                        throw new DomainProblem(
                            category: $error->status === 401 ? ProblemCategory::Authentication : ProblemCategory::Authorization,
                            errorCode: 'views.access_denied',
                            detail: $error->getMessage(),
                            httpStatusOverride: $error->status,
                            previous: $error,
                        );
                    } catch (DomainProblem $error) {
                        if ($error->httpStatus() === 403) {
                            $lastDenied = $error;

                            continue;
                        }
                        throw $error;
                    }
                }

                if ($resolvedMaps === []) {
                    throw new DomainProblem(
                        category: ProblemCategory::Authorization,
                        errorCode: 'views.access_denied',
                        detail: sprintf('View access to "%s" is denied.', $entityType->value),
                        previous: $lastDenied,
                    );
                }

                if (count($resolvedMaps) === 1) {
                    return $resolvedMaps[0];
                }

                $rank = static fn (FieldAccessMode $mode): int => match ($mode) {
                    FieldAccessMode::HIDDEN => 0,
                    FieldAccessMode::MASKED => 1,
                    FieldAccessMode::READ_ONLY => 2,
                    FieldAccessMode::EDITABLE => 3,
                };

                $combined = $resolvedMaps[0];
                foreach (array_slice($resolvedMaps, 1) as $next) {
                    foreach ($fields as $field) {
                        $current = $combined[$field] ?? FieldAccessMode::HIDDEN;
                        $candidate = $next[$field] ?? FieldAccessMode::HIDDEN;
                        if ($rank($candidate) < $rank($current)) {
                            $combined[$field] = $candidate;
                        }
                    }
                }

                return $combined;
            }
        });

        $this->app->singleton(ViewAstFlsSanitizer::class);
        $this->app->singleton(FilterAstCompiler::class, PgFilterAstCompiler::class);
        $this->app->singleton(SavedViewExecutionService::class, static fn (Application $c): SavedViewExecutionService => new SavedViewExecutionService(
            views: $c->make(SavedViewRepository::class),
            shares: $c->make(SavedViewShareRepository::class),
            fieldPolicies: $c->make(FieldPolicyResolver::class),
            sanitizer: $c->make(ViewAstFlsSanitizer::class),
            compiler: $c->make(FilterAstCompiler::class),
            executors: $c->make(SavedViewExecutorRegistry::class),
            access: $c->make(AccessPipeline::class),
        ));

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

        $this->app->singleton(CreateSavedViewAction::class, static fn (Application $c): CreateSavedViewAction => new CreateSavedViewAction(
            views: $c->make(SavedViewRepository::class),
            fieldPolicies: $c->make(FieldPolicyResolver::class),
            sanitizer: $c->make(ViewAstFlsSanitizer::class),
            fieldCatalog: $c->make(EntityFieldCatalog::class),
        ));
        $this->app->singleton(UpdateSavedViewAction::class);
        $this->app->singleton(DeleteSavedViewAction::class);
        $this->app->singleton(ShareSavedViewAction::class);
        $this->app->singleton(ListSavedViewsQuery::class, static fn (Application $c): ListSavedViewsQuery => new ListSavedViewsQuery(
            views: $c->make(SavedViewRepository::class),
            fieldCatalog: $c->make(EntityFieldCatalog::class),
        ));
        $this->app->singleton(GetSavedViewQuery::class);
        $this->app->singleton(ExecuteSavedViewQuery::class, static fn (Application $c): ExecuteSavedViewQuery => new ExecuteSavedViewQuery(
            executionService: $c->make(SavedViewExecutionService::class),
            fieldCatalog: $c->make(EntityFieldCatalog::class),
        ));
    }

    public function boot(TenantSqlGuard $sql, Router $router): void
    {
        foreach (['saved_views', 'saved_view_shares', 'saved_view_pins'] as $table) {
            foreach (['tenant', 'tenant_queue'] as $connection) {
                $sql->register($connection, 'views', $table, 'company_id');
            }
        }

        if (! $this->app->routesAreCached()) {
            SavedViewsEndpointCatalog::register($router, $this->app);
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
                supportedScopes: PermissionScopes::WORKSPACE,
            ),
            new PermissionDefinition(
                key: 'views.view.execute',
                domain: 'views',
                title: 'Execute saved views',
                description: 'Allows executing saved view queries with FLS anti-oracle enforcement.',
                supportedScopes: PermissionScopes::WORKSPACE,
            ),
            new PermissionDefinition(
                key: 'views.view.create',
                domain: 'views',
                title: 'Create saved views',
                description: 'Allows creating private or shared saved views.',
                supportedScopes: PermissionScopes::WORKSPACE,
            ),
            new PermissionDefinition(
                key: 'views.view.edit',
                domain: 'views',
                title: 'Edit and share saved views',
                description: 'Allows updating saved views and managing share grants.',
                supportedScopes: PermissionScopes::WORKSPACE,
            ),
            new PermissionDefinition(
                key: 'views.view.delete',
                domain: 'views',
                title: 'Delete saved views',
                description: 'Allows permanently deleting owned saved views.',
                supportedScopes: PermissionScopes::WORKSPACE,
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
