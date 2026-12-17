<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Access\Infrastructure;

use App\Tenancy\OrgScopeFacility;
use FlexChassis\Kernel\Database\ScopedDatabasePort;
use FlexChassis\Kernel\Entitlements\TariffGatePort;
use FlexChassis\Runtime\Operations\CompiledOperationSpec;
use FlexChassis\Runtime\Operations\FieldProjectionHook;
use FlexChassis\Wire\WireError;
use FlexCrm\Modules\Access\Application\Actions\AssignRoleAction;
use FlexCrm\Modules\Access\Application\Actions\CreateRoleAction;
use FlexCrm\Modules\Access\Application\Actions\GrantEntityShareAction;
use FlexCrm\Modules\Access\Application\Actions\ReleaseAppSeatAction;
use FlexCrm\Modules\Access\Application\Actions\RevokeEntityShareAction;
use FlexCrm\Modules\Access\Application\Actions\RevokeRoleAction;
use FlexCrm\Modules\Access\Application\Actions\SwitchActiveRoleAction;
use FlexCrm\Modules\Access\Application\Actions\UpdateRoleAction;
use FlexCrm\Modules\Access\Application\Queries\EvaluateAccessBatchQuery;
use FlexCrm\Modules\Access\Application\Queries\ExplainDecisionQuery;
use FlexCrm\Modules\Access\Application\Queries\GetActiveContextQuery;
use FlexCrm\Modules\Access\Application\Queries\GetFlsMaskQuery;
use FlexCrm\Modules\Access\Application\Queries\GetRolePermissionsQuery;
use FlexCrm\Modules\Access\Application\Queries\ListPermissionCatalogQuery;
use FlexCrm\Modules\Access\Application\Queries\ListRolesQuery;
use FlexCrm\Modules\Access\Application\Queries\ListUserAssignmentsQuery;
use FlexCrm\Modules\Access\Application\Queries\ResolveUiPlacementsQuery;
use FlexCrm\Modules\Access\Application\Services\ExportEpochFencedCursor;
use FlexCrm\Modules\Access\Application\Services\FieldPolicyEnforcer;
use FlexCrm\Modules\Access\Application\Services\LeakproofQueryCompiler;
use FlexCrm\Modules\Access\Application\Services\PermissionCatalogCompilationPass;
use FlexCrm\Modules\Access\Application\Services\PlacementResolver;
use FlexCrm\Modules\Access\Application\Services\SignedTariffGate;
use FlexCrm\Modules\Access\Application\Services\TenantPermissionCatalogSynchronizer;
use FlexCrm\Modules\Access\Application\Services\TenantSeatCustodyCoordinator;
use FlexCrm\Modules\Access\Domain\Contracts\ActiveRoleSessionRepository;
use FlexCrm\Modules\Access\Domain\Contracts\AppSeatProjectionRepository;
use FlexCrm\Modules\Access\Domain\Contracts\EpochFenceRepository;
use FlexCrm\Modules\Access\Domain\Contracts\RoleAssignmentRepository;
use FlexCrm\Modules\Access\Domain\Contracts\RolePresetLineageRepository;
use FlexCrm\Modules\Access\Domain\Contracts\RoleRepository;
use FlexCrm\Modules\Access\Domain\Guards\AntiEscalationPolicyGuard;
use FlexCrm\Modules\Access\Domain\ValueObjects\AuthzContextToken;
use FlexCrm\Modules\Access\Domain\ValueObjects\CompiledPermissionCatalog;
use FlexCrm\Modules\Access\Infrastructure\AzGuard\AccessScopeQueryFilter;
use FlexCrm\Modules\Access\Infrastructure\AzGuard\ActorSubjectResolver;
use FlexCrm\Modules\Access\Infrastructure\AzGuard\AdmittedClaimsExtractor;
use FlexCrm\Modules\Access\Infrastructure\AzGuard\AntiEscalationChangeParticipant;
use FlexCrm\Modules\Access\Infrastructure\AzGuard\AppSeatEntitlementRestriction;
use FlexCrm\Modules\Access\Infrastructure\AzGuard\CompiledPermissionCatalogSource;
use FlexCrm\Modules\Access\Infrastructure\AzGuard\EntityResourceScopeResolver;
use FlexCrm\Modules\Access\Infrastructure\AzGuard\EpochFenceReadGuard;
use FlexCrm\Modules\Access\Infrastructure\AzGuard\FlexCrmAccessContext;
use FlexCrm\Modules\Access\Infrastructure\AzGuard\ExplainTraceAfterHook;
use FlexCrm\Modules\Access\Infrastructure\AzGuard\FourEpochCacheKeySaltProvider;
use FlexCrm\Modules\Access\Infrastructure\AzGuard\OrgLtreeAssignmentScopeEvaluator;
use FlexCrm\Modules\Access\Infrastructure\AzGuard\OverQuotaReadOnlyRestriction;
use FlexCrm\Modules\Access\Infrastructure\AzGuard\StageScopeGrantCondition;
use FlexCrm\Modules\Access\Infrastructure\AzGuard\TariffEntitlementRestriction;
use FlexCrm\Modules\Access\Infrastructure\AzGuard\TenantDynamicConnectionResolver;
use FlexCrm\Modules\Access\Infrastructure\AzGuard\TenantRoleAndGrantSource;
use FlexCrm\Modules\Access\Infrastructure\AzGuard\Tx0GuardBeforeHook;
use FlexCrm\Modules\Access\Infrastructure\Cache\RedisAuthzEpochCache;
use FlexCrm\Modules\Access\Infrastructure\Cache\RedisEntitlementSeatCache;
use FlexCrm\Modules\Access\Infrastructure\Catalog\AccessControlPermissionContributor;
use FlexCrm\Modules\Access\Infrastructure\Catalog\WireInfrastructurePermissionContributor;
use FlexCrm\Modules\Access\Infrastructure\Console\CompileAccessCatalogCommand;
use FlexCrm\Modules\Access\Infrastructure\Persistence\PgActiveRoleSessionRepository;
use FlexCrm\Modules\Access\Infrastructure\Persistence\PgAppSeatProjectionRepository;
use FlexCrm\Modules\Access\Infrastructure\Persistence\PgEntityFieldSearchIndexRepository;
use FlexCrm\Modules\Access\Infrastructure\Persistence\PgEpochFenceRepository;
use FlexCrm\Modules\Access\Infrastructure\Repositories\PgActiveSessionSnapshotRepository;
use FlexCrm\Modules\Access\Infrastructure\Persistence\PgRoleAssignmentRepository;
use FlexCrm\Modules\Access\Infrastructure\Persistence\PgRolePresetLineageRepository;
use FlexCrm\Modules\Access\Infrastructure\Persistence\PgRoleRepository;
use FlexCrm\Modules\Access\Infrastructure\Repositories\ExplainObjectAccessRepository;
use FlexCrm\Modules\Access\Infrastructure\Runtime\AccessControlFieldProjectionHook;
use FlexChassis\Wire\Client\WireClient;
use FlexChassis\Wire\Client\WireInTransactionException;
use FlexChassis\Wire\Signing\WireContext;
use FlexCrm\Sdk\ModuleManifest;
use FlexCrm\Sdk\Placements\AppPlacementDescriptor;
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

    public const string UI_PLACEMENT_TAG = 'flexcrm.ui.placements';

    public function __construct(mixed $app = null)
    {
        if ($app instanceof Application) {
            parent::__construct($app);
        }
    }

    public function register(): void
    {
        $this->app->singleton(self::class, static fn (): self => new self());
        $this->app->scoped(ExplainObjectAccessRepository::class);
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

        $tenantConnection = static fn (Application $c): \Closure => static fn (): ConnectionInterface =>
            $c->bound(OrgScopeFacility::ACTIVE)
                ? $c->make(TenantDynamicConnectionResolver::class)->connection()
                : $c->make(DatabaseManager::class)->connection('tenant_direct');

        $this->app->singleton(
            RolePresetLineageRepository::class,
            static fn (Application $c): RolePresetLineageRepository => new PgRolePresetLineageRepository($tenantConnection($c)),
        );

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
        $this->app->singleton(
            AppSeatProjectionRepository::class,
            static fn (Application $c): AppSeatProjectionRepository => new PgAppSeatProjectionRepository($tenantConnection($c)),
        );

        $txGuard = static function (Application $c): \Closure {
            return static function () use ($c): void {
                if (!$c->bound(DatabaseManager::class)) {
                    return;
                }
                foreach ($c->make(DatabaseManager::class)->getConnections() as $connection) {
                    if ($connection->transactionLevel() > 0) {
                        throw new WireInTransactionException();
                    }
                }
            };
        };

        $this->app->singleton(
            RedisEntitlementSeatCache::class,
            static fn (Application $c): RedisEntitlementSeatCache => new RedisEntitlementSeatCache(
                redis: $c->make('redis')->connection($c->make('config')->get('cache.stores.tenant.connection')),
                transactionGuard: $txGuard($c),
            ),
        );

        $this->app->singleton(SignedTariffGate::class, static function (Application $c): SignedTariffGate {
            /** @var array<string, string> $publicKeys */
            $publicKeys = (array) $c->make('config')->get('entitlements.ed25519_public_keys', []);
            $seatCache = $c->make(RedisEntitlementSeatCache::class);

            return new SignedTariffGate(
                publicKeysByKid: $publicKeys,
                snapshotJsonResolver: static fn (string $accountId): ?string => $seatCache->getSignedSnapshot($accountId),
                seatProjections: $c->make(AppSeatProjectionRepository::class),
                seatCacheReader: static fn (string $accountId, string $userId, string $slotKey, int $poolEpoch): ?array => $seatCache->getSeat($accountId, $userId, $slotKey, $poolEpoch),
            );
        });
        $this->app->bind(TariffGatePort::class, SignedTariffGate::class);

        $this->app->singleton(TenantSeatCustodyCoordinator::class, static fn (Application $c): TenantSeatCustodyCoordinator => new TenantSeatCustodyCoordinator(
            projections: $c->make(AppSeatProjectionRepository::class),
            epochFence: $c->make(EpochFenceRepository::class),
            roleSessions: $c->make(ActiveRoleSessionRepository::class),
            roles: $c->make(RoleRepository::class),
            redisWarmup: static function (string $accountId, string $slotKey, int $poolEpoch, array $liveAssignments) use ($c): void {
                $c->make(RedisEntitlementSeatCache::class)->warmSeatEpoch($accountId, $poolEpoch, $liveAssignments);
            },
        ));

        $this->app->singleton(AntiEscalationPolicyGuard::class);
        $this->app->singleton(TenantRoleAndGrantSource::class);
        $this->app->singleton(StageScopeGrantCondition::class);
        $this->app->singleton(TariffEntitlementRestriction::class, static fn (Application $c): TariffEntitlementRestriction => new TariffEntitlementRestriction(
            context: null,
            tariffGate: $c->make(SignedTariffGate::class),
            catalog: $c->make(CompiledPermissionCatalog::class),
        ));
        $this->app->singleton(AppSeatEntitlementRestriction::class, static fn (Application $c): AppSeatEntitlementRestriction => new AppSeatEntitlementRestriction(
            catalog: $c->make(CompiledPermissionCatalog::class),
            seatChecker: null,
            signedTariffGate: $c->make(SignedTariffGate::class),
        ));
        $this->app->singleton(OverQuotaReadOnlyRestriction::class, static fn (Application $c): OverQuotaReadOnlyRestriction => new OverQuotaReadOnlyRestriction(
            poolStateResolver: null,
            signedTariffGate: $c->make(SignedTariffGate::class),
            catalog: $c->make(CompiledPermissionCatalog::class),
        ));
        $this->app->singleton(OrgLtreeAssignmentScopeEvaluator::class);
        $this->app->singleton(EntityResourceScopeResolver::class);
        $this->app->singleton(FourEpochCacheKeySaltProvider::class, static fn (Application $c): FourEpochCacheKeySaltProvider => new FourEpochCacheKeySaltProvider(
            $c,
            $c->make(EpochFenceRepository::class),
        ));
        $this->app->scoped(EpochFenceReadGuard::class, static fn (Application $c): EpochFenceReadGuard => new EpochFenceReadGuard(
            $c->make(EpochFenceRepository::class),
            admittedScopeResolver: static fn (string $account): ?array => self::admittedScope($c, $account),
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
            redis: $c->make('redis')->connection($c->make('config')->get('cache.stores.tenant.connection')),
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

        // E6.3: 4-contour FLS enforcer, anti-oracle LeakproofQueryCompiler, FTS index repo,
        // ExportEpochFencedCursor, and host-injected Ring 0 FieldProjectionHook.
        $this->app->singleton(FieldPolicyEnforcer::class);
        $this->app->singleton(
            LeakproofQueryCompiler::class,
            static fn (Application $c): LeakproofQueryCompiler => new LeakproofQueryCompiler(
                $c->make(FieldPolicyEnforcer::class),
            ),
        );
        $this->app->singleton(
            PgEntityFieldSearchIndexRepository::class,
            static fn (Application $c): PgEntityFieldSearchIndexRepository => new PgEntityFieldSearchIndexRepository(
                $tenantConnection($c),
                $c->make(LeakproofQueryCompiler::class),
            ),
        );
        $this->app->singleton(
            ExportEpochFencedCursor::class,
            static fn (Application $c): ExportEpochFencedCursor => new ExportEpochFencedCursor(
                fieldPolicyEnforcer: $c->make(FieldPolicyEnforcer::class),
                epochFenceRepository: $c->make(EpochFenceRepository::class),
                readOnlyTxRunner: static function (array $txContext, \Closure $callback) use ($c): array {
                    $db = $c->make(DatabaseManager::class)->connection('tenant_direct');
                    $visiblePgArray = $txContext['visible_company_ids'] === []
                        ? '{}'
                        : '{'.implode(',', $txContext['visible_company_ids']).'}';

                    $db->beginTransaction();
                    try {
                        $db->statement('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ, READ ONLY');
                        $db->selectOne(<<<'SQL'
                            SELECT
                                pg_catalog.set_config('flexcrm.account_id', ?, true),
                                pg_catalog.set_config('flexcrm.active_company_id', ?, true),
                                pg_catalog.set_config('flexcrm.company_id', ?, true),
                                pg_catalog.set_config('flexcrm.company_mode', ?, true),
                                pg_catalog.set_config('flexcrm.visible_company_ids', ?, true),
                                pg_catalog.set_config('flexcrm.actor_user_id', ?, true),
                                pg_catalog.set_config('flexcrm.actor_id', ?, true),
                                pg_catalog.set_config('flexcrm.active_role_id', ?, true)
                            SQL, [
                            $txContext['account_id'],
                            $txContext['company_id'],
                            $txContext['company_id'],
                            count($txContext['visible_company_ids']) > 1 ? 'holding_subtree' : 'single',
                            $visiblePgArray,
                            $txContext['actor_id'],
                            $txContext['actor_id'],
                            $txContext['active_role_id'],
                        ], false);

                        $page = $callback();
                        $db->commit();

                        return $page;
                    } catch (\Throwable $error) {
                        if ($db->transactionLevel() > 0) {
                            $db->rollBack();
                        }
                        throw $error;
                    }
                },
            ),
        );
        $this->app->singleton(
            AccessControlFieldProjectionHook::class,
            static fn (Application $c): AccessControlFieldProjectionHook => new AccessControlFieldProjectionHook(
                enforcer: $c->make(FieldPolicyEnforcer::class),
                policyResolver: static function (CompiledOperationSpec $op, object $ctx) use ($c): ?array {
                    if (!$c->bound(AuthzContextToken::class)) {
                        return null;
                    }
                    $token = $c->make(AuthzContextToken::class);
                    $parts = explode('.', $op->operationId);
                    if (count($parts) < 2) {
                        return null;
                    }
                    $entityType = $parts[0].'.'.$parts[1];
                    if (!isset($token->flsPolicyMap[$entityType])) {
                        return null;
                    }

                    return [
                        'entity_type' => $entityType,
                        'policy' => $token->flsPolicyMap[$entityType],
                    ];
                },
            ),
        );
        $this->app->singleton(
            FieldProjectionHook::class,
            static fn (Application $c): FieldProjectionHook => $c->make(AccessControlFieldProjectionHook::class),
        );

        // E6.6: PlacementResolver (5-factor intersection + Redis cluster hash-tag cache)
        $this->app->singleton(
            PlacementResolver::class,
            static function (Application $c) use ($txGuard): PlacementResolver {
                $registeredPlacements = self::resolveRegisteredPlacements($c);
                $guard = $txGuard($c);
                $redisConnection = static fn (): mixed => $c->bound('redis')
                    ? $c->make('redis')->connection($c->make('config')->get('cache.stores.tenant.connection'))
                    : null;

                return new PlacementResolver(
                    registeredPlacements: $registeredPlacements,
                    tariffGate: $c->make(SignedTariffGate::class),
                    signedTariffGate: $c->make(SignedTariffGate::class),
                    seatProjections: $c->make(AppSeatProjectionRepository::class),
                    roles: $c->make(RoleRepository::class),
                    epochFence: $c->make(EpochFenceRepository::class),
                    installedAppsResolver: self::makeInstalledAppsResolver($c, $registeredPlacements),
                    cacheReader: static function (string $key) use ($guard, $redisConnection): ?string {
                        $guard();
                        $redis = $redisConnection();
                        if ($redis === null || !method_exists($redis, 'command')) {
                            return null;
                        }
                        $raw = $redis->command('GET', [$key]);

                        return is_string($raw) && $raw !== '' ? $raw : null;
                    },
                    cacheWriter: static function (string $key, string $value, int $ttlSeconds) use ($guard, $redisConnection): void {
                        $guard();
                        $redis = $redisConnection();
                        if ($redis === null || !method_exists($redis, 'command')) {
                            return;
                        }
                        $redis->command('SETEX', [$key, max(1, $ttlSeconds), $value]);
                    },
                    transactionGuard: $guard,
                );
            },
        );
    }

    /**
     * Resolves declared UI placement descriptors from container tag/binding and config (`flexcrm.ui.placements`).
     *
     * @return list<AppPlacementDescriptor>
     */
    private static function resolveRegisteredPlacements(Application $c): array
    {
        $byId = [];
        $collect = static function (iterable $items) use (&$byId): void {
            foreach ($items as $item) {
                if ($item instanceof AppPlacementDescriptor) {
                    $byId[$item->placementId] = $item;
                }
            }
        };

        $collect($c->tagged(self::UI_PLACEMENT_TAG));

        if ($c->bound(self::UI_PLACEMENT_TAG)) {
            $bound = $c->make(self::UI_PLACEMENT_TAG);
            if ($bound instanceof AppPlacementDescriptor) {
                $byId[$bound->placementId] = $bound;
            } elseif (is_iterable($bound)) {
                $collect($bound);
            }
        }

        if ($c->bound('config')) {
            $configured = $c->make('config')->get(self::UI_PLACEMENT_TAG, []);
            if (is_iterable($configured)) {
                $collect($configured);
            }
        }

        return array_values($byId);
    }

    /**
     * Builds the Factor-1 (`InstallActive`) installed-apps resolver backed by config and `access.acc_seat_pool_caps`.
     *
     * @param list<AppPlacementDescriptor> $registeredPlacements
     * @return \Closure(string): list<string>
     */
    private static function makeInstalledAppsResolver(Application $c, array $registeredPlacements): \Closure
    {
        return static function (string $accountId) use ($c, $registeredPlacements): array {
            $slugs = [];
            $slotSlugMap = [];

            if ($c->bound('config')) {
                $config = $c->make('config');
                $configured = $config->get('flexcrm.ui.installed_apps', []);
                if (is_array($configured)) {
                    if (isset($configured[$accountId]) && is_array($configured[$accountId])) {
                        foreach ($configured[$accountId] as $slug) {
                            if (is_string($slug) && $slug !== '') {
                                $slugs[$slug] = true;
                            }
                        }
                    } else {
                        foreach ($configured as $key => $slug) {
                            if (is_int($key) && is_string($slug) && $slug !== '') {
                                $slugs[$slug] = true;
                            }
                        }
                    }
                }

                $rawMap = $config->get('flexcrm.ui.slot_app_slug_map', []);
                if (is_array($rawMap)) {
                    foreach ($rawMap as $slotKey => $mappedSlug) {
                        if (is_string($slotKey) && is_string($mappedSlug) && $mappedSlug !== '') {
                            $slotSlugMap[$slotKey] = $mappedSlug;
                        }
                    }
                }
            }

            if ($c->bound(AppSeatProjectionRepository::class)) {
                $caps = $c->make(AppSeatProjectionRepository::class)->findAllPoolCaps($accountId);
                foreach ($caps as $slotKey => $cap) {
                    if (($cap['pool_state'] ?? '') === 'suspended_unpaid') {
                        continue;
                    }
                    if (isset($slotSlugMap[$slotKey])) {
                        $slugs[$slotSlugMap[$slotKey]] = true;
                    }
                    if (str_starts_with($slotKey, 'app:')) {
                        $slugs[substr($slotKey, 4)] = true;
                    } elseif ($slotKey === 'plan:base') {
                        foreach ($registeredPlacements as $descriptor) {
                            if ($descriptor->requiredAppSlot === null || $descriptor->requiredAppSlot === 'plan:base') {
                                $slugs[$descriptor->appSlug] = true;
                            }
                        }
                    }
                }
            }

            return array_keys($slugs);
        };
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
        return [
            GetActiveContextQuery::class,
            ListPermissionCatalogQuery::class,
            ListRolesQuery::class,
            GetRolePermissionsQuery::class,
            ListUserAssignmentsQuery::class,
            ExplainDecisionQuery::class,
            GetFlsMaskQuery::class,
            EvaluateAccessBatchQuery::class,
            ResolveUiPlacementsQuery::class,
            CreateRoleAction::class,
            UpdateRoleAction::class,
            AssignRoleAction::class,
            RevokeRoleAction::class,
            GrantEntityShareAction::class,
            RevokeEntityShareAction::class,
            SwitchActiveRoleAction::class,
            ReleaseAppSeatAction::class,
        ];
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

    /** @return array{actor_id:string, identity:string, revision:string}|null */
    private static function admittedScope(Application $app, string $account): ?array
    {
        if (!$app->bound(OrgScopeFacility::ACTIVE) || !$app->bound('request')) {
            return null;
        }
        try {
            $claims = $app->make(AdmittedClaimsExtractor::class)->extract(FlexCrmAccessContext::class.'.delegation');
            if ($claims['account_id'] !== $account) {
                return null;
            }
            $database = $app->make(ScopedDatabasePort::class);
            if (!$database->isActive()) {
                return null;
            }
            $scope = $database->scope();
            if (!$scope->verifyBinding || $scope->binding === null || $scope->accountId !== $account
                || $scope->scopeId !== $claims['company_id'] || $scope->actorId !== $claims['actor_id']
                || $scope->activeRoleId !== $claims['active_role_id'] || $scope->scopeMode->isSystem()
                || $database->connection() !== $app->make(TenantDynamicConnectionResolver::class)->connection()) {
                return null;
            }
            $versions = $app->make(PgActiveSessionSnapshotRepository::class)->fetchVersionHeader(
                $database->connection(), $claims, $claims['policy_epoch'],
            )['versions'];
        } catch (WireError) {
            return null;
        }

        return [
            'actor_id' => $claims['actor_id'],
            'identity' => hash('sha256', json_encode([
                $scope->binding->identityKey(), $scope->scopeId, $scope->scopeMode->value,
                $scope->actorId, $scope->activeRoleId, $claims['principal_type'], $claims['principal_id'],
                $versions['session_id'], $versions['assignment_id'],
            ], JSON_THROW_ON_ERROR)),
            'revision' => hash('sha256', json_encode($versions, JSON_THROW_ON_ERROR)),
        ];
    }
}
