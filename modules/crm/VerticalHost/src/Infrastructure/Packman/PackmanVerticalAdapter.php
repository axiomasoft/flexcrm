<?php

declare(strict_types=1);

namespace FlexCrm\Modules\VerticalHost\Infrastructure\Packman;

use DateTimeImmutable;
use DateTimeZone;
use FlexCMS\Kernel\Entitlements\TariffGatePort;
use FlexCMS\Kernel\Problem\DomainProblem;
use FlexCMS\Kernel\Problem\ProblemCategory;
use FlexCrm\Modules\VerticalHost\Application\Services\PlacementResolver;
use FlexCrm\Modules\VerticalHost\Application\Services\ThreeWaySeedSynchronizer;
use FlexCrm\Modules\VerticalHost\Application\Services\VerticalCoreWiringOrchestrator;
use FlexCrm\Modules\VerticalHost\Domain\Contracts\InstalledAppRepository;
use FlexCrm\Modules\VerticalHost\Domain\Contracts\VerticalRegistry;
use FlexCrm\Modules\VerticalHost\Domain\ValueObjects\AppLifecycleState;
use FlexCrm\Modules\VerticalHost\Domain\ValueObjects\PlacementMatchContext;
use FlexCrm\Modules\VerticalHost\Domain\ValueObjects\ResolvedPlacement;
use FlexCrm\Sdk\Verticals\PurgeBlocker;
use FlexCrm\Sdk\Verticals\VerticalModule;
use Illuminate\Support\ServiceProvider;
use Packman\Context\Contracts\ContextScopeInterface;
use Packman\Modules\Contracts\Definition\ModuleRegistrar;
use Packman\Modules\Contracts\Entities\EntityRegistry;
use Packman\Modules\Contracts\Entities\EntityRegistryHook;
use Packman\Modules\Contracts\Lifecycle\DisableHook;
use Packman\Modules\Contracts\Lifecycle\EnableHook;
use Packman\Modules\Contracts\Lifecycle\ModuleActivationGate;
use Packman\Modules\Contracts\Lifecycle\PurgeHook;
use Packman\Modules\Contracts\Lifecycle\RecordsRegistrar;
use Packman\Modules\Contracts\Lifecycle\UpgradeHook;
use Packman\Modules\Data\Entities\EntityDefinition;
use Packman\Modules\Data\Lifecycle\ModuleRuntimeContext;
use Packman\Modules\Enums\Entities\Capability;
use Packman\Modules\Exceptions\Entities\EntityNotFound;
use Packman\Panels\Builder\Panel;
use Packman\Panels\Builder\PanelBuilder;
use Packman\Panels\Contracts\Admission\PanelAdmissionGate;
use Packman\Panels\Contracts\Registry\PanelPlugin;
use Packman\Panels\Data\Panel\PanelPluginContext;
use Packman\Panels\Data\Panel\PanelSettings;
use Packman\Panels\Enums\Panel\Reads;
use Packman\Panels\Enums\Panel\StateRefresh;

/**
 * Pure composition adapter (`0 extends`) bridging Ring 1 `FlexCrm\Sdk\Verticals\VerticalModule`
 * and AOT `bootstrap/cache/verticals.php` descriptors onto the host `Packman\Modules\*`
 * (`ModuleRegistrar`, `ModuleActivationGate`, `EnableHook`, `UpgradeHook`, `DisableHook`,
 * `PurgeHook`, `EntityRegistryHook`) and `Packman\Panels\*` (`PanelPlugin`, `PanelAdmissionGate`) SPIs.
 */
final readonly class PackmanVerticalAdapter
{
    public function __construct(
        private VerticalRegistry $verticalRegistry,
        private InstalledAppRepository $installedApps,
        private ThreeWaySeedSynchronizer $seedSynchronizer,
        private VerticalCoreWiringOrchestrator $wiringOrchestrator,
        private PlacementResolver $placementResolver,
        private ?TariffGatePort $tariffGate = null,
        private ?ModuleRegistrar $moduleRegistrar = null,
        private ?ModuleActivationGate $moduleActivationGate = null,
        private ?EnableHook $enableHook = null,
        private ?UpgradeHook $upgradeHook = null,
        private ?DisableHook $disableHook = null,
        private ?PurgeHook $purgeHook = null,
        private ?EntityRegistryHook $entityRegistryHook = null,
        private ?PanelPlugin $panelPlugin = null,
        private ?PanelAdmissionGate $panelAdmissionGate = null,
    ) {}

    /**
     * Returns the canonical Packman Modules & Panels SPI contract FQCNs composed by this adapter.
     *
     * @return list<class-string>
     */
    #[\NoDiscard]
    public static function expectedContractInterfaces(): array
    {
        return [
            ModuleRegistrar::class,
            ModuleActivationGate::class,
            EnableHook::class,
            UpgradeHook::class,
            DisableHook::class,
            PurgeHook::class,
            EntityRegistryHook::class,
            PanelPlugin::class,
            PanelAdmissionGate::class,
        ];
    }

    /**
     * Returns all currently bound Packman SPI contract instances keyed by interface FQCN.
     *
     * @return array<class-string, object>
     */
    #[\NoDiscard]
    public function composedContracts(): array
    {
        $contracts = [];
        $map = [
            ModuleRegistrar::class => $this->moduleRegistrar,
            ModuleActivationGate::class => $this->moduleActivationGate,
            EnableHook::class => $this->enableHook,
            UpgradeHook::class => $this->upgradeHook,
            DisableHook::class => $this->disableHook,
            PurgeHook::class => $this->purgeHook,
            EntityRegistryHook::class => $this->entityRegistryHook,
            PanelPlugin::class => $this->panelPlugin,
            PanelAdmissionGate::class => $this->panelAdmissionGate,
        ];
        foreach ($map as $fqcn => $instance) {
            if ($instance !== null) {
                $contracts[$fqcn] = $instance;
            }
        }

        return $contracts;
    }

    /**
     * `ModuleRegistrar` composition bridge: registers AOT-compiled descriptors from
     * `bootstrap/cache/verticals.php` with zero runtime filesystem scanning.
     *
     * @return array<string, array<string, mixed>>
     */
    #[\NoDiscard]
    public function registerCompiledModules(): array
    {
        $registered = [];
        /** @var list<class-string> $providersToRegister */
        $providersToRegister = [];

        foreach ($this->verticalRegistry->allManifests() as $slug => $manifest) {
            if (($manifest['delivery_tier'] ?? null) !== 'native_vertical') {
                continue;
            }

            $entrypoints = is_array($manifest['php_entrypoints'] ?? null) ? $manifest['php_entrypoints'] : [];
            $moduleClass = is_string($entrypoints['module_class'] ?? null) && $entrypoints['module_class'] !== ''
                ? $entrypoints['module_class']
                : null;
            if ($moduleClass !== null && is_subclass_of($moduleClass, ServiceProvider::class)) {
                $providersToRegister[] = $moduleClass;
            }

            $descriptor = [
                'slug' => $slug,
                'app_code' => $manifest['app_code'] ?? '',
                'version' => $manifest['version'] ?? '1.0.0',
                'tariff_slot' => $manifest['tariff_slot'] ?? ('app:'.$slug),
                'schema_name' => is_array($manifest['database'] ?? null) ? ($manifest['database']['schema_name'] ?? '') : '',
                'module_class' => $moduleClass,
                'zero_runtime_ddl' => true,
            ];
            $registered[$slug] = $descriptor;
        }

        $packmanRegistered = [];
        if ($this->moduleRegistrar !== null) {
            if ($providersToRegister !== []) {
                $this->moduleRegistrar->register(...$providersToRegister);
            }
            $packmanRegistered = $this->moduleRegistrar->registered();
        }

        foreach ($registered as $slug => $descriptor) {
            $moduleClass = $descriptor['module_class'];
            $registered[$slug]['packman_registered'] = is_string($moduleClass)
                && in_array($moduleClass, $packmanRegistered, true);
        }

        return $registered;
    }

    /**
     * `ModuleActivationGate` composition bridge: fails closed unless `TariffGate`,
     * `mod.installed_apps`, and the composed `ModuleActivationGate` permit activation.
     */
    #[\NoDiscard]
    public function assertActivationAllowed(
        string $accountId,
        string $slug,
        int $policyEpoch = 1,
        ?ContextScopeInterface $packmanContext = null,
        string $edition = 'default',
    ): bool {
        $manifest = $this->verticalRegistry->findManifestBySlug($slug);
        if ($manifest === null) {
            throw new DomainProblem(
                category: ProblemCategory::NotFound,
                errorCode: 'vertical_host.app_not_found',
                detail: sprintf('Vertical "%s" is not present in compiled registry.', $slug),
            );
        }

        $slot = (string) ($manifest['tariff_slot'] ?? ('app:'.$slug));
        if ($this->tariffGate === null || ! $this->tariffGate->hasFeature($accountId, $slot, true, $policyEpoch)) {
            throw new DomainProblem(
                category: ProblemCategory::EntitlementRequired,
                errorCode: 'entitlements.tariff_slot_required',
                detail: sprintf('Tariff slot "%s" is inactive for account.', $slot),
                httpStatusOverride: 403,
            );
        }

        $installed = $this->installedApps->findBySlug($accountId, $slug);
        if ($installed !== null && ! $installed->lifecycleState->allowsRead()) {
            throw new DomainProblem(
                category: ProblemCategory::Conflict,
                errorCode: 'vertical_host.app_not_active',
                detail: sprintf('Vertical "%s" cannot activate in state "%s".', $slug, $installed->lifecycleState->value),
            );
        }

        if ($this->moduleActivationGate !== null) {
            $scope = $packmanContext ?? $this->contextScopeForAccount($accountId);
            $decision = $this->moduleActivationGate->check($scope, $slug, $edition);
            if (! $decision->allowed) {
                throw new DomainProblem(
                    category: ProblemCategory::EntitlementRequired,
                    errorCode: 'entitlements.tariff_slot_required',
                    detail: $decision->reason ?? sprintf('Module activation gate denied "%s" for edition "%s".', $slug, $edition),
                    context: array_filter([
                        'slug' => $slug,
                        'edition' => $edition,
                        'upgrade_hint' => $decision->upgradeHint,
                    ], static fn (mixed $v): bool => $v !== null),
                    httpStatusOverride: 403,
                );
            }
        }

        return true;
    }

    /**
     * `EnableHook` composition bridge: delegates to `VerticalLifecycleHook::seedDefaults()` via
     * `ThreeWaySeedSynchronizer` (strictly DML, zero DDL) and invokes the composed `EnableHook`.
     *
     * @return array{seed_checksum_sha256: string, created_keys: list<string>}
     */
    #[\NoDiscard]
    public function onEnable(
        VerticalModule $module,
        string $accountId,
        string $installedAppId,
        string $version,
        ?DateTimeImmutable $now = null,
        ?ModuleRuntimeContext $runtimeContext = null,
    ): array {
        $seeds = $module->lifecycle()->seedDefaults($accountId, $version);

        $synced = $this->seedSynchronizer->synchronizeOnInstall(
            accountId: $accountId,
            installedAppId: $installedAppId,
            vendorVersion: $version,
            seedSpecs: $seeds,
            now: $now ?? new DateTimeImmutable('now', new DateTimeZone('UTC')),
        );

        if ($this->enableHook !== null) {
            $ctx = $runtimeContext ?? $this->runtimeContextFor($module->slug(), $accountId);
            foreach ($synced['created_keys'] as $createdKey) {
                $ctx->records->claim(
                    $module->slug(),
                    'seed_artifact',
                    $createdKey,
                    ['installed_app_id' => $installedAppId, 'version' => $version],
                );
            }
            ($this->enableHook)($ctx);
        }

        return $synced;
    }

    /**
     * `UpgradeHook` composition bridge: delegates to `VerticalLifecycleHook::upgradeSeeded()` via
     * `ThreeWaySeedSynchronizer` (preserves user customizations, blocks silent critical grants)
     * and invokes the composed `UpgradeHook`.
     *
     * @param array<string, string> $permissionRiskClasses
     * @return array<string, mixed>
     */
    #[\NoDiscard]
    public function onUpgrade(
        VerticalModule $module,
        string $accountId,
        string $installedAppId,
        string $fromVersion,
        string $toVersion,
        array $permissionRiskClasses = [],
        ?DateTimeImmutable $now = null,
        ?ModuleRuntimeContext $runtimeContext = null,
    ): array {
        $upgradeSpecs = $module->lifecycle()->upgradeSeeded($accountId, $fromVersion, $toVersion);

        $synced = $this->seedSynchronizer->synchronizeOnUpgrade(
            accountId: $accountId,
            installedAppId: $installedAppId,
            toVendorVersion: $toVersion,
            upgradeSpecs: $upgradeSpecs,
            permissionRiskClasses: $permissionRiskClasses,
            now: $now ?? new DateTimeImmutable('now', new DateTimeZone('UTC')),
        );

        if ($this->upgradeHook !== null) {
            $ctx = $runtimeContext ?? $this->runtimeContextFor($module->slug(), $accountId);
            ($this->upgradeHook)($ctx);
        }

        return $synced;
    }

    /**
     * `DisableHook` composition bridge: transitions to `suspended_readonly` with zero data loss
     * and invokes the composed `DisableHook`.
     */
    #[\NoDiscard]
    public function onDisable(
        string $accountId,
        string $slug,
        ?DateTimeImmutable $now = null,
        ?ModuleRuntimeContext $runtimeContext = null,
    ): AppLifecycleState {
        $installed = $this->installedApps->findBySlug($accountId, $slug);
        if ($installed === null) {
            throw new DomainProblem(
                category: ProblemCategory::NotFound,
                errorCode: 'vertical_host.app_not_installed',
                detail: sprintf('Vertical "%s" is not installed.', $slug),
            );
        }

        $suspended = $installed->withState(
            nextState: AppLifecycleState::SuspendedReadonly,
            updatedAt: $now ?? new DateTimeImmutable('now', new DateTimeZone('UTC')),
        );
        $this->installedApps->save($suspended);

        if ($this->disableHook !== null) {
            $ctx = $runtimeContext ?? $this->runtimeContextFor($slug, $accountId);
            ($this->disableHook)($ctx);
        }

        return $suspended->lifecycleState;
    }

    /**
     * `PurgeHook` composition bridge: fails closed if any statutory retention or custody blocker
     * is reported by `VerticalLifecycleHook::inspectPurgeBlockers()` (S12), otherwise invokes the
     * composed `PurgeHook`.
     *
     * @return list<PurgeBlocker>
     */
    #[\NoDiscard]
    public function assertPurgePermitted(
        VerticalModule $module,
        string $accountId,
        ?ModuleRuntimeContext $runtimeContext = null,
    ): array {
        $blockers = $module->lifecycle()->inspectPurgeBlockers($accountId);
        if ($blockers !== []) {
            throw new DomainProblem(
                category: ProblemCategory::Conflict,
                errorCode: 'vertical_host.purge_blocked_by_retention',
                detail: sprintf('Purge blocked for vertical "%s" by %d statutory retention hold(s).', $module->slug(), count($blockers)),
                context: [
                    'slug' => $module->slug(),
                    'blocker_count' => count($blockers),
                    'first_blocker' => $blockers[0]->blockerCode,
                ],
            );
        }

        if ($this->purgeHook !== null) {
            $ctx = $runtimeContext ?? $this->runtimeContextFor($module->slug(), $accountId);
            ($this->purgeHook)($ctx);
        }

        return [];
    }

    /**
     * `EntityRegistryHook` composition bridge: wires `VerticalEntityTypeContributor` into all 10 core contours
     * and invokes the composed `EntityRegistryHook`.
     *
     * @return array<string, array<string, array<string, mixed>>>
     */
    #[\NoDiscard]
    public function registerEntityTypes(VerticalModule $module, ?EntityRegistry $entityRegistry = null): array
    {
        $wired = $this->wiringOrchestrator->wireContributor($module->entityTypes());

        if ($this->entityRegistryHook !== null) {
            $registry = $entityRegistry ?? $this->buildEntityRegistryFromModule($module);
            $this->entityRegistryHook->wire($registry);
        }

        return $wired;
    }

    /**
     * `PanelPlugin` + `PanelAdmissionGate` composition bridge: registers panel additions via
     * `PanelPlugin`, enforces `PanelAdmissionGate`, and resolves `native_packman_panel` placements
     * strictly for actors holding a personal `AppSeat`.
     *
     * @return list<ResolvedPlacement>
     */
    #[\NoDiscard]
    public function resolveAdmittedPanels(
        PlacementMatchContext $ctx,
        ?Panel $panel = null,
        ?object $subject = null,
        ?ContextScopeInterface $tenant = null,
        ?string $scopeType = null,
        ?string $scopeId = null,
        ?PanelBuilder $panelBuilder = null,
        ?PanelPluginContext $panelPluginContext = null,
    ): array {
        $pluginId = null;
        if ($this->panelPlugin !== null) {
            $pluginId = $this->panelPlugin->id();
            if ($panelBuilder !== null) {
                $pluginContext = $panelPluginContext ?? new PanelPluginContext(
                    panelId: $panel?->id() ?? 'vertical-host',
                    pluginId: $pluginId,
                    buildId: sprintf('e%d-s%d', $ctx->roleEpoch, $ctx->appSeatEpoch),
                );
                $this->panelPlugin->register($panelBuilder, $pluginContext);
            }
        }

        if ($this->panelAdmissionGate !== null) {
            $effectivePanel = $panel ?? $this->defaultPanelForContext($ctx, $pluginId);
            $actorSubject = $subject ?? (object) [
                'user_id' => $ctx->actorUserId,
                'account_id' => $ctx->accountId,
                'is_account_owner' => $ctx->isAccountOwner,
            ];
            $tenantScope = $tenant ?? $this->contextScopeForAccount($ctx->accountId);

            $isMember = $this->panelAdmissionGate->isMember($effectivePanel, $actorSubject, $tenantScope, $scopeType, $scopeId);
            $hasRole = $this->panelAdmissionGate->hasRole($effectivePanel, $actorSubject, $tenantScope, $scopeType, $scopeId);
            $allowsEntry = $this->panelAdmissionGate->allowsEntry($effectivePanel, $actorSubject, $tenantScope, $ctx->slot, $scopeType, $scopeId);
            if ($scopeType !== null && $scopeType !== '') {
                $_childScopes = $this->panelAdmissionGate->childScopesWithRole($effectivePanel, $actorSubject, $tenantScope, $scopeType);
            }

            if (! $isMember || ! $hasRole || ! $allowsEntry) {
                return [];
            }
        }

        return array_values(array_filter(
            $this->placementResolver->resolve($ctx),
            static fn (ResolvedPlacement $p): bool => $p->renderMode === 'native_packman_panel',
        ));
    }

    private function contextScopeForAccount(string $accountId): ContextScopeInterface
    {
        return new readonly class($accountId) implements ContextScopeInterface
        {
            public function __construct(private string $accountId) {}

            public function id(): string
            {
                return $this->accountId;
            }
        };
    }

    private function runtimeContextFor(string $moduleSlug, string $accountId): ModuleRuntimeContext
    {
        $records = new class implements RecordsRegistrar
        {
            /** @var array<string, array<string, mixed>> */
            public array $claimed = [];

            public function claim(string $module, string $recordType, string $reference, array $meta = []): void
            {
                $this->claimed[$module.':'.$recordType.':'.$reference] = $meta;
            }

            public function release(string $module, string $recordType, string $reference): void
            {
                unset($this->claimed[$module.':'.$recordType.':'.$reference]);
            }
        };

        return new ModuleRuntimeContext(
            module: $moduleSlug,
            tenant: $this->contextScopeForAccount($accountId),
            records: $records,
        );
    }

    private function buildEntityRegistryFromModule(VerticalModule $module): EntityRegistry
    {
        $contributor = $module->entityTypes();
        $slug = $contributor->verticalSlug();
        /** @var array<string, EntityDefinition> $byHandle */
        $byHandle = [];

        foreach ($contributor->entityTypes() as $descriptor) {
            $capabilities = [Capability::Auditable];
            $driveProfile = $descriptor->extensions['driveProfile'] ?? null;
            if (is_object($driveProfile) && property_exists($driveProfile, 'enabled') && $driveProfile->enabled) {
                $capabilities[] = Capability::Documentable;
            }
            $discussionProfile = $descriptor->extensions['discussionProfile'] ?? null;
            if (is_object($discussionProfile) && property_exists($discussionProfile, 'enabled') && $discussionProfile->enabled) {
                $capabilities[] = Capability::Commentable;
            }
            if ($descriptor->supportsBoards) {
                $capabilities[] = Capability::Workflowable;
            }
            if ($descriptor->supportsSavedViews) {
                $capabilities[] = Capability::Searchable;
            }

            $handle = $descriptor->typeKey->value;
            $byHandle[$handle] = new EntityDefinition(
                handle: $handle,
                model: $descriptor::class,
                table: $descriptor->qualifiedTable,
                module: $slug,
                labelSingular: $descriptor->displayName,
                labelPlural: $descriptor->displayName,
                capabilities: $capabilities,
                fields: [],
                titleAttribute: null,
            );
        }

        return new readonly class($byHandle) implements EntityRegistry
        {
            /** @param array<string, EntityDefinition> $definitions */
            public function __construct(private array $definitions) {}

            public function get(string $handle): EntityDefinition
            {
                return $this->definitions[$handle] ?? throw new EntityNotFound($handle);
            }

            public function has(string $handle): bool
            {
                return array_key_exists($handle, $this->definitions);
            }

            public function all(?ContextScopeInterface $ctx = null): array
            {
                return array_values($this->definitions);
            }

            public function byCapability(Capability $cap, ?ContextScopeInterface $ctx = null): array
            {
                return array_values(array_filter(
                    $this->definitions,
                    static fn (EntityDefinition $def): bool => in_array($cap, $def->capabilities, true),
                ));
            }

            public function forModel(string $modelClass): ?EntityDefinition
            {
                foreach ($this->definitions as $def) {
                    if ($def->model === $modelClass) {
                        return $def;
                    }
                }

                return null;
            }
        };
    }

    private function defaultPanelForContext(PlacementMatchContext $ctx, ?string $pluginId): Panel
    {
        $settings = new PanelSettings(
            resourcePrefix: 'verticals',
            cacheStore: null,
            cacheTtl: 300,
            cacheGeneration: 1,
            reads: Reads::Primary,
            stateRefresh: StateRefresh::Request,
            traceDecisions: false,
            origins: [
                PanelSettings::RESOURCE_PREFIX => 'default',
                PanelSettings::CACHE_STORE => 'default',
                PanelSettings::CACHE_TTL => 'default',
                PanelSettings::CACHE_GENERATION => 'default',
                PanelSettings::READS => 'default',
                PanelSettings::STATE_REFRESH => 'default',
                PanelSettings::TRACE_DECISIONS => 'default',
            ],
        );

        return new Panel(
            id: 'vertical-host',
            label: 'Vertical Host',
            description: null,
            default: true,
            settings: $settings,
            subjectModels: [],
            pluginIds: $pluginId !== null ? [$pluginId] : [],
            requiredCapabilities: $ctx->activeCapabilities,
        );
    }
}
