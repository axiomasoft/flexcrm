<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Access\Application\Services;

use Closure;
use FlexChassis\Kernel\Entitlements\TariffGatePort;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Problem\ProblemCategory;
use FlexCrm\Modules\Access\Domain\Contracts\AppSeatProjectionRepository;
use FlexCrm\Modules\Access\Domain\Contracts\EpochFenceRepository;
use FlexCrm\Modules\Access\Domain\Contracts\RoleRepository;
use FlexCrm\Sdk\Placements\AppPlacementDescriptor;
use FlexCrm\Sdk\Placements\PlacementSlot;

/**
 * 5-factor UI placement resolver (`ADR-N24`, `S05` §2.2) computing:
 *
 * `InstallActive ∩ TariffAllows ∩ HasAppSeat ∩ RoleHasCaps ∩ TargetMatches`
 *
 * with Redis Cluster hash-tagged caching strictly outside DB transactions (`S04`):
 * `{ui:<accountId>}:placements:<actorId>:<role_epoch>:<app_seat_epoch>`
 */
final readonly class PlacementResolver
{
    public const int DEFAULT_CACHE_TTL_SECONDS = 300;

    /**
     * @param list<AppPlacementDescriptor> $registeredPlacements
     * @param ?Closure(string): list<string> $installedAppsResolver Returns active installed `appSlug`s for `$accountId`
     * @param ?Closure(string): ?string $cacheReader Reads serialized JSON by Redis key
     * @param ?Closure(string, string, int): void $cacheWriter Writes serialized JSON by Redis key with TTL
     * @param ?Closure(): void $transactionGuard Asserts DB transaction depth === 0 before Redis I/O (`S04`)
     */
    public function __construct(
        private array $registeredPlacements = [],
        private ?TariffGatePort $tariffGate = null,
        private ?SignedTariffGate $signedTariffGate = null,
        private ?AppSeatProjectionRepository $seatProjections = null,
        private ?RoleRepository $roles = null,
        private ?EpochFenceRepository $epochFence = null,
        private ?Closure $installedAppsResolver = null,
        private ?Closure $cacheReader = null,
        private ?Closure $cacheWriter = null,
        private ?Closure $transactionGuard = null,
        private int $cacheTtlSeconds = self::DEFAULT_CACHE_TTL_SECONDS,
    ) {}

    /**
     * Builds the canonical Redis Cluster hash-tagged placement cache key (`S05` §2.2).
     */
    #[\NoDiscard]
    public static function cacheKey(
        string $accountId,
        string $actorId,
        int $roleEpoch,
        int $appSeatEpoch,
    ): string {
        return sprintf(
            '{ui:%s}:placements:%s:%d:%d',
            strtolower($accountId),
            strtolower($actorId),
            max(0, $roleEpoch),
            max(0, $appSeatEpoch),
        );
    }

    /**
     * Resolves visible placements for an actor via 5-factor intersection:
     * 1. `InstallActive`: app is installed and active for the account (`core` / native placements allowed when no app filter disables them).
     * 2. `TariffAllows`: account has an active verified entitlement for `requiredAppSlot` (when declared).
     * 3. `HasAppSeat`: actor personally holds a verified live `AppSeat` for `app:*` slots (zero AccountOwner bypass!).
     * 4. `RoleHasCaps`: actor's single active role holds `requiredPermission` (when declared).
     * 5. `TargetMatches`: slot filter and entity type target filter match the placement descriptor.
     *
     * @param list<string> $licensedAppSlots Fallback licensed slots from verified context when no gate is bound
     * @param ?list<string> $overrideRolePermissions Optional pre-resolved active role permission keys
     * @param ?list<string> $overrideInstalledApps Optional pre-resolved active installed app slugs
     * @return array{
     *     cache_key: string,
     *     from_cache: bool,
     *     role_epoch: int,
     *     app_seat_epoch: int,
     *     placements: list<array{
     *         placement_id: string,
     *         app_slug: string,
     *         slot: string,
     *         surface_mode: string,
     *         title: string,
     *         entrypoint: string,
     *         required_app_slot: ?string,
     *         required_permission: ?string,
     *         target_entity_types: list<string>,
     *         sort_order: int
     *     }>
     * }
     */
    #[\NoDiscard]
    public function resolve(
        string $accountId,
        string $actorId,
        ?string $activeRoleId,
        ?PlacementSlot $slotFilter = null,
        ?string $targetEntityType = null,
        array $licensedAppSlots = [],
        ?array $overrideRolePermissions = null,
        ?array $overrideInstalledApps = null,
    ): array {
        $epochs = $this->resolveEpochs($accountId, $actorId);
        $roleEpoch = $epochs['role_epoch'];
        $appSeatEpoch = $epochs['app_seat_epoch'];
        $baseCacheKey = self::cacheKey($accountId, $actorId, $roleEpoch, $appSeatEpoch);

        // Cache stores the full actor-scoped resolved set under the canonical key;
        // slot/entity-type filtering is applied deterministically on read.
        $allVisible = null;
        $fromCache = false;

        if ($this->cacheReader !== null) {
            $this->assertOutsideTransaction();
            $cachedJson = ($this->cacheReader)($baseCacheKey);
            if (is_string($cachedJson) && $cachedJson !== '') {
                $decoded = json_decode($cachedJson, true);
                if (is_array($decoded) && array_is_list($decoded)) {
                    /** @var list<array{placement_id: string, app_slug: string, slot: string, surface_mode: string, title: string, entrypoint: string, required_app_slot: ?string, required_permission: ?string, target_entity_types: list<string>, sort_order: int}> $decoded */
                    $allVisible = $decoded;
                    $fromCache = true;
                }
            }
        }

        if ($allVisible === null) {
            $hasInstalledAppsSource = $overrideInstalledApps !== null || $this->installedAppsResolver !== null;
            $installedApps = $overrideInstalledApps ?? $this->resolveInstalledApps($accountId);
            $installedSet = array_fill_keys($installedApps, true);
            $rolePermissions = $overrideRolePermissions ?? $this->resolveActiveRolePermissions($accountId, $activeRoleId);
            $rolePermSet = array_fill_keys($rolePermissions, true);

            $evaluated = [];
            foreach ($this->registeredPlacements as $descriptor) {
                // Factor 1: InstallActive (S11 fail-closed on app:* slots)
                if (!$this->isInstallActive($descriptor, $installedApps, $installedSet, $hasInstalledAppsSource)) {
                    continue;
                }

                // Factor 2: TariffAllows
                if (!$this->tariffAllows($accountId, $descriptor->requiredAppSlot, $licensedAppSlots)) {
                    continue;
                }

                // Factor 3: HasAppSeat (strictly personal for `app:*`; zero AccountOwner bypass)
                if (!$this->actorHasAppSeat($accountId, $actorId, $descriptor->requiredAppSlot)) {
                    continue;
                }

                // Factor 4: RoleHasCaps (SingleActiveRole)
                if ($descriptor->requiredPermission !== null && !isset($rolePermSet[$descriptor->requiredPermission])) {
                    continue;
                }

                $evaluated[] = [
                    'placement_id' => $descriptor->placementId,
                    'app_slug' => $descriptor->appSlug,
                    'slot' => $descriptor->slot->value,
                    'surface_mode' => $descriptor->surfaceMode->value,
                    'title' => $descriptor->title,
                    'entrypoint' => $descriptor->entrypoint,
                    'required_app_slot' => $descriptor->requiredAppSlot,
                    'required_permission' => $descriptor->requiredPermission,
                    'target_entity_types' => $descriptor->targetEntityTypes,
                    'sort_order' => $descriptor->sortOrder,
                ];
            }

            usort(
                $evaluated,
                static fn (array $a, array $b): int => [$a['sort_order'], $a['placement_id']] <=> [$b['sort_order'], $b['placement_id']],
            );

            $allVisible = $evaluated;

            if ($this->cacheWriter !== null) {
                $this->assertOutsideTransaction();
                $encoded = json_encode(
                    $allVisible,
                    JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE,
                );
                ($this->cacheWriter)($baseCacheKey, $encoded, $this->cacheTtlSeconds);
            }
        }

        // Factor 5: TargetMatches (slot filter + entity type target filter)
        $matched = [];
        foreach ($allVisible as $item) {
            if ($slotFilter !== null && $item['slot'] !== $slotFilter->value) {
                continue;
            }
            if ($targetEntityType !== null && $targetEntityType !== '') {
                $targets = $item['target_entity_types'];
                if ($targets !== [] && !in_array($targetEntityType, $targets, true)) {
                    continue;
                }
            }
            $matched[] = $item;
        }

        return [
            'cache_key' => $baseCacheKey,
            'from_cache' => $fromCache,
            'role_epoch' => $roleEpoch,
            'app_seat_epoch' => $appSeatEpoch,
            'placements' => $matched,
        ];
    }

    /**
     * @return array{role_epoch: int, app_seat_epoch: int}
     */
    private function resolveEpochs(string $accountId, string $actorId): array
    {
        if ($this->epochFence === null) {
            throw self::missingEpochFence();
        }

        $vector = $this->epochFence->readVector($accountId, $actorId);
        if ($vector === null) {
            throw self::missingEpochFence();
        }

        return [
            'role_epoch' => (int) $vector['role_epoch'],
            'app_seat_epoch' => (int) $vector['app_seat_epoch'],
        ];
    }

    private static function missingEpochFence(): DomainProblem
    {
        return new DomainProblem(
            category: ProblemCategory::Authorization,
            errorCode: 'access.epoch_fence_missing',
            detail: 'Epoch fence is missing; refusing to serve the epoch-1 placement set.',
        );
    }

    /**
     * Factor 1 (`InstallActive`, `S11`):
     * App-scoped placements (`app:*`) always fail closed unless an installed-apps source
     * (`installedAppsResolver` or `$overrideInstalledApps`) is present, non-empty, and includes `$descriptor->appSlug`.
     *
     * @param list<string> $installedApps
     * @param array<string, true> $installedSet
     */
    private function isInstallActive(
        AppPlacementDescriptor $descriptor,
        array $installedApps,
        array $installedSet,
        bool $hasInstalledAppsSource,
    ): bool {
        $isAppScoped = $descriptor->requiredAppSlot !== null && str_starts_with($descriptor->requiredAppSlot, 'app:');
        if ($isAppScoped) {
            return $hasInstalledAppsSource
                && $installedApps !== []
                && isset($installedSet[$descriptor->appSlug]);
        }

        if ($installedApps !== [] && !isset($installedSet[$descriptor->appSlug])) {
            return false;
        }

        return true;
    }

    /**
     * @return list<string>
     */
    private function resolveInstalledApps(string $accountId): array
    {
        if ($this->installedAppsResolver === null) {
            return [];
        }

        return ($this->installedAppsResolver)($accountId);
    }

    /**
     * @return list<string>
     */
    private function resolveActiveRolePermissions(string $accountId, ?string $activeRoleId): array
    {
        if ($activeRoleId === null || $activeRoleId === '' || $this->roles === null) {
            return [];
        }

        $role = $this->roles->findById($accountId, $activeRoleId);
        if ($role === null || $role['is_archived']) {
            return [];
        }

        return array_keys($this->roles->permissionsForRole($accountId, $activeRoleId));
    }

    /**
     * @param list<string> $licensedAppSlots
     */
    private function tariffAllows(string $accountId, ?string $requiredAppSlot, array $licensedAppSlots): bool
    {
        if ($requiredAppSlot === null || $requiredAppSlot === '' || $requiredAppSlot === 'plan:base') {
            return true;
        }

        $gate = $this->signedTariffGate ?? $this->tariffGate;
        if ($gate !== null) {
            return $gate->hasFeature($accountId, $requiredAppSlot, write: false);
        }

        return in_array($requiredAppSlot, $licensedAppSlots, true);
    }

    private function actorHasAppSeat(string $accountId, string $actorId, ?string $requiredAppSlot): bool
    {
        if ($requiredAppSlot === null || !str_starts_with($requiredAppSlot, 'app:')) {
            return true;
        }

        if ($this->signedTariffGate !== null) {
            try {
                $decision = $this->signedTariffGate->requireAppSeat(
                    accountId: $accountId,
                    actorId: $actorId,
                    appSlot: $requiredAppSlot,
                    intent: SignedTariffGate::INTENT_READ,
                );

                return $decision['allowed'] === true;
            } catch (\Throwable) {
                return false;
            }
        }

        if ($this->seatProjections !== null) {
            $seat = $this->seatProjections->findLiveAssignment($accountId, $actorId, $requiredAppSlot);

            return $seat !== null && in_array($seat['status'], ['active', 'read_only_excess'], true);
        }

        // Fail closed when app:* seat cannot be proven (S11).
        return false;
    }

    private function assertOutsideTransaction(): void
    {
        if ($this->transactionGuard !== null) {
            ($this->transactionGuard)();
        }
    }
}
