<?php

declare(strict_types=1);

namespace FlexCrm\Modules\VerticalHost\Infrastructure\Packman;

use DateTimeImmutable;
use DateTimeZone;
use FlexChassis\Kernel\Entitlements\TariffGatePort;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Problem\ProblemCategory;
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
use Packman\Modules\Contracts\Definition\ModuleRegistrar;
use Packman\Modules\Contracts\Entities\EntityRegistryHook;
use Packman\Modules\Contracts\Lifecycle\DisableHook;
use Packman\Modules\Contracts\Lifecycle\EnableHook;
use Packman\Modules\Contracts\Lifecycle\ModuleActivationGate;
use Packman\Modules\Contracts\Lifecycle\PurgeHook;
use Packman\Modules\Contracts\Lifecycle\UpgradeHook;
use Packman\Panels\Contracts\Admission\PanelAdmissionGate;
use Packman\Panels\Contracts\Registry\PanelPlugin;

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
        foreach ($this->verticalRegistry->allManifests() as $slug => $manifest) {
            if (($manifest['delivery_tier'] ?? null) !== 'native_vertical') {
                continue;
            }
            $descriptor = [
                'slug' => $slug,
                'app_code' => $manifest['app_code'] ?? '',
                'version' => $manifest['version'] ?? '1.0.0',
                'tariff_slot' => $manifest['tariff_slot'] ?? ('app:'.$slug),
                'schema_name' => is_array($manifest['database'] ?? null) ? ($manifest['database']['schema_name'] ?? '') : '',
                'zero_runtime_ddl' => true,
            ];
            $registered[$slug] = $descriptor;
        }

        return $registered;
    }

    /**
     * `ModuleActivationGate` composition bridge: fails closed unless `TariffGate` and
     * `mod.installed_apps` permit activation.
     */
    #[\NoDiscard]
    public function assertActivationAllowed(string $accountId, string $slug, int $policyEpoch = 1): bool
    {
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

        return true;
    }

    /**
     * `EnableHook` composition bridge: delegates to `VerticalLifecycleHook::seedDefaults()` via
     * `ThreeWaySeedSynchronizer` (strictly DML, zero DDL).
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
    ): array {
        $seeds = $module->lifecycle()->seedDefaults($accountId, $version);

        return $this->seedSynchronizer->synchronizeOnInstall(
            accountId: $accountId,
            installedAppId: $installedAppId,
            vendorVersion: $version,
            seedSpecs: $seeds,
            now: $now ?? new DateTimeImmutable('now', new DateTimeZone('UTC')),
        );
    }

    /**
     * `UpgradeHook` composition bridge: delegates to `VerticalLifecycleHook::upgradeSeeded()` via
     * `ThreeWaySeedSynchronizer` (preserves user customizations, blocks silent critical grants).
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
    ): array {
        $upgradeSpecs = $module->lifecycle()->upgradeSeeded($accountId, $fromVersion, $toVersion);

        return $this->seedSynchronizer->synchronizeOnUpgrade(
            accountId: $accountId,
            installedAppId: $installedAppId,
            toVendorVersion: $toVersion,
            upgradeSpecs: $upgradeSpecs,
            permissionRiskClasses: $permissionRiskClasses,
            now: $now ?? new DateTimeImmutable('now', new DateTimeZone('UTC')),
        );
    }

    /**
     * `DisableHook` composition bridge: transitions to `suspended_readonly` with zero data loss.
     */
    #[\NoDiscard]
    public function onDisable(string $accountId, string $slug, ?DateTimeImmutable $now = null): AppLifecycleState
    {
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

        return $suspended->lifecycleState;
    }

    /**
     * `PurgeHook` composition bridge: fails closed if any statutory retention or custody blocker
     * is reported by `VerticalLifecycleHook::inspectPurgeBlockers()` (S12).
     *
     * @return list<PurgeBlocker>
     */
    #[\NoDiscard]
    public function assertPurgePermitted(VerticalModule $module, string $accountId): array
    {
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

        return [];
    }

    /**
     * `EntityRegistryHook` composition bridge: wires `VerticalEntityTypeContributor` into all 10 core contours.
     *
     * @return array<string, array<string, array<string, mixed>>>
     */
    #[\NoDiscard]
    public function registerEntityTypes(VerticalModule $module): array
    {
        return $this->wiringOrchestrator->wireContributor($module->entityTypes());
    }

    /**
     * `PanelPlugin` + `PanelAdmissionGate` composition bridge: resolves `native_packman_panel`
     * placements strictly for actors holding a personal `AppSeat`.
     *
     * @return list<ResolvedPlacement>
     */
    #[\NoDiscard]
    public function resolveAdmittedPanels(PlacementMatchContext $ctx): array
    {
        return array_values(array_filter(
            $this->placementResolver->resolve($ctx),
            static fn (ResolvedPlacement $p): bool => $p->renderMode === 'native_packman_panel',
        ));
    }
}
