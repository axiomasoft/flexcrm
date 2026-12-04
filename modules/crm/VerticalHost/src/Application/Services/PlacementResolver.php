<?php

declare(strict_types=1);

namespace FlexCrm\Modules\VerticalHost\Application\Services;

use Closure;
use FlexChassis\Kernel\Json\JcsCanonicalizer;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Problem\ProblemCategory;
use FlexCrm\Modules\Access\Contracts\FieldPolicyEnforcer;
use FlexCrm\Modules\VerticalHost\Domain\Contracts\InstalledAppRepository;
use FlexCrm\Modules\VerticalHost\Domain\Entities\InstalledApp;
use FlexCrm\Modules\VerticalHost\Domain\ValueObjects\PlacementMatchContext;
use FlexCrm\Modules\VerticalHost\Domain\ValueObjects\ResolvedPlacement;

/**
 * Evaluates the 5-factor `AppPlacements` visibility intersection in `Tx0`:
 *   `InstallActive ∩ TariffAllows ∩ HasAppSeat ∩ RoleHasCaps ∩ TargetMatches`
 *
 * Invariants:
 * - Zero account-owner bypass (`CF-11`, `ADR-N21`): an account owner without a personal seat
 *   in `access.acc_app_seat_assignments` receives 0 placements and `403 entitlements.app_seat_required`
 *   when attempting to enter the app.
 * - Caches resolved placements in Redis Cluster hash-tagged key
 *   `{ui:<acc>}:placements:<user>:<company>:<role_epoch>:<seat_epoch>:<slot_or_entity>`
 *   which automatically invalidates when `role_epoch` or `app_seat_epoch` increments.
 * - Projects declarative SDUI payloads through `FieldPolicyEnforcer::projectRead()`.
 */
final readonly class PlacementResolver
{
    /**
     * @param ?Closure(string): ?string $cacheReader `(string $key): ?string` in Tx0
     * @param ?Closure(string, string, int): void $cacheWriter `(string $key, string $json, int $ttlSeconds): void` in Tx0
     */
    public function __construct(
        private InstalledAppRepository $installedApps,
        private ?FieldPolicyEnforcer $fieldPolicyEnforcer = null,
        private ?Closure $cacheReader = null,
        private ?Closure $cacheWriter = null,
        private JcsCanonicalizer $canonicalizer = new JcsCanonicalizer(),
        private int $cacheTtlSeconds = 300,
    ) {}

    /**
     * Enforces mandatory personal `AppSeat` check before entering an installed vertical/app.
     * Account owners (`org.account.manage_ownership`) NEVER bypass `AppSeat` (`CF-11`).
     */
    #[\NoDiscard]
    public function assertAppEntryAllowed(InstalledApp $app, PlacementMatchContext $ctx): bool
    {
        if (! $app->lifecycleState->allowsRead()) {
            throw new DomainProblem(
                category: ProblemCategory::PreconditionFailed,
                errorCode: 'vertical_host.app_not_active',
                detail: sprintf('Application "%s" is not in a readable lifecycle state.', $app->slug),
                context: ['slug' => $app->slug, 'state' => $app->lifecycleState->value],
                httpStatusOverride: 409,
            );
        }

        if (! $this->tariffAllowsApp($app, $ctx, null)) {
            throw new DomainProblem(
                category: ProblemCategory::EntitlementRequired,
                errorCode: 'entitlements.tariff_slot_required',
                detail: sprintf('Tariff slot "%s" is not active for this account.', $app->tariffSlot),
                context: ['slug' => $app->slug, 'slot' => $app->tariffSlot],
                httpStatusOverride: 403,
            );
        }

        $requiresSeat = true;
        $permBlock = $app->manifestSnapshot['permissions'] ?? null;
        if (is_array($permBlock) && array_key_exists('requires_app_seat', $permBlock)) {
            $requiresSeat = (bool) $permBlock['requires_app_seat'];
        }

        if ($requiresSeat && ! $this->actorHasPersonalAppSeat($app, $ctx)) {
            throw new DomainProblem(
                category: ProblemCategory::Authorization,
                errorCode: 'entitlements.app_seat_required',
                detail: sprintf(
                    'Personal AppSeat for "%s" is required in access.acc_app_seat_assignments (owner bypass is forbidden).',
                    $app->tariffSlot,
                ),
                context: [
                    'slug' => $app->slug,
                    'slot' => $app->tariffSlot,
                    'is_account_owner' => $ctx->isAccountOwner,
                ],
                httpStatusOverride: 403,
            );
        }

        return true;
    }

    /**
     * @return list<ResolvedPlacement>
     */
    #[\NoDiscard]
    public function resolve(PlacementMatchContext $ctx): array
    {
        $cacheKey = $ctx->redisCacheKey();
        $canUseCache = $ctx->rawSduiPayloadsByCode === null && $ctx->fieldPolicy === null;

        if ($canUseCache && $this->cacheReader !== null) {
            $cachedJson = ($this->cacheReader)($cacheKey);
            if (is_string($cachedJson) && $cachedJson !== '') {
                /** @var mixed $decoded */
                $decoded = json_decode($cachedJson, true, 32, JSON_THROW_ON_ERROR);
                if (is_array($decoded) && array_is_list($decoded)) {
                    return array_values(array_map(
                        static fn (mixed $row): ResolvedPlacement => ResolvedPlacement::fromArray(is_array($row) ? $row : []),
                        $decoded,
                    ));
                }
            }
        }

        $apps = $this->installedApps->listForAccount($ctx->accountId);
        $matched = [];

        foreach ($apps as $app) {
            // Factor 1: InstallActive
            if (! $app->lifecycleState->allowsRead()) {
                continue;
            }

            $manifest = $app->manifestSnapshot;
            $placements = $manifest['placements'] ?? [];
            if (! is_array($placements)) {
                continue;
            }

            $manifestRequiresSeat = true;
            if (is_array($manifest['permissions'] ?? null) && array_key_exists('requires_app_seat', $manifest['permissions'])) {
                $manifestRequiresSeat = (bool) $manifest['permissions']['requires_app_seat'];
            }

            foreach ($placements as $spec) {
                if (! is_array($spec)) {
                    continue;
                }

                // Factor 5a: Slot match
                $specSlot = (string) ($spec['slot'] ?? '');
                if ($specSlot !== $ctx->slot) {
                    continue;
                }

                // Factor 5b: TargetMatches (`target_filter.entity_types`)
                if (! $this->targetMatches($spec, $ctx)) {
                    continue;
                }

                $accessGate = is_array($spec['access_gate'] ?? null) ? $spec['access_gate'] : [];
                $minTariffFeature = isset($accessGate['min_tariff_feature']) && is_string($accessGate['min_tariff_feature'])
                    ? $accessGate['min_tariff_feature']
                    : null;

                // Factor 2: TariffAllows
                if (! $this->tariffAllowsApp($app, $ctx, $minTariffFeature)) {
                    continue;
                }

                // Factor 3: HasAppSeat (strictly zero owner bypass!)
                $placementRequiresSeat = array_key_exists('require_app_seat', $accessGate)
                    ? (bool) $accessGate['require_app_seat']
                    : $manifestRequiresSeat;

                if ($placementRequiresSeat && ! $this->actorHasPersonalAppSeat($app, $ctx)) {
                    continue;
                }

                // Factor 4: RoleHasCaps
                $requiredCaps = is_array($accessGate['required_capabilities'] ?? null)
                    ? $accessGate['required_capabilities']
                    : [];
                if (! $this->roleHasCapabilities($requiredCaps, $ctx)) {
                    continue;
                }

                $placementCode = (string) ($spec['placement_code'] ?? '');
                if ($placementCode === '') {
                    continue;
                }

                $entryUrl = null;
                if (is_array($spec['frame_source'] ?? null) && is_string($spec['frame_source']['entry_url'] ?? null)) {
                    $entryUrl = $spec['frame_source']['entry_url'];
                } elseif (is_array($spec['sdui_source'] ?? null) && is_string($spec['sdui_source']['endpoint_path'] ?? null)) {
                    $entryUrl = $spec['sdui_source']['endpoint_path'];
                }

                $sanitizedSduiJson = $this->projectSduiPayloadIfPresent($placementCode, $ctx);

                $matched[] = new ResolvedPlacement(
                    placementCode: $placementCode,
                    appSlug: $app->slug,
                    slot: $specSlot,
                    renderMode: (string) ($spec['render_mode'] ?? 'declarative_sdui'),
                    i18nTitleKey: (string) ($spec['i18n_title_key'] ?? $placementCode),
                    priority: (int) ($spec['priority'] ?? 100),
                    icon: isset($spec['icon']) && is_string($spec['icon']) ? $spec['icon'] : null,
                    entryUrl: $entryUrl,
                    sanitizedSduiJson: $sanitizedSduiJson,
                );
            }
        }

        usort(
            $matched,
            static fn (ResolvedPlacement $a, ResolvedPlacement $b): int => [$a->priority, $a->placementCode] <=> [$b->priority, $b->placementCode],
        );

        if ($canUseCache && $this->cacheWriter !== null) {
            $serialized = $this->canonicalizer->canonicalizeValue(
                array_map(static fn (ResolvedPlacement $p): array => $p->toArray(), $matched),
                true,
            );
            ($this->cacheWriter)($cacheKey, $serialized, $this->cacheTtlSeconds);
        }

        return $matched;
    }

    private function tariffAllowsApp(InstalledApp $app, PlacementMatchContext $ctx, ?string $minFeature): bool
    {
        $slotAllowed = in_array($app->tariffSlot, $ctx->entitledTariffSlots, true)
            || ($app->companionExternalSlot !== null && in_array($app->companionExternalSlot, $ctx->entitledTariffSlots, true));

        if (! $slotAllowed) {
            return false;
        }

        if ($minFeature !== null && $minFeature !== '' && ! in_array($minFeature, $ctx->entitledFeatures, true)) {
            return false;
        }

        return true;
    }

    private function actorHasPersonalAppSeat(InstalledApp $app, PlacementMatchContext $ctx): bool
    {
        if (in_array($app->tariffSlot, $ctx->assignedAppSlots, true)) {
            return true;
        }

        if ($app->companionExternalSlot !== null && in_array($app->companionExternalSlot, $ctx->assignedAppSlots, true)) {
            return true;
        }

        return false;
    }

    /**
     * @param array<mixed> $requiredCapabilities
     */
    private function roleHasCapabilities(array $requiredCapabilities, PlacementMatchContext $ctx): bool
    {
        foreach ($requiredCapabilities as $cap) {
            if (! is_string($cap) || $cap === '') {
                continue;
            }
            if (! in_array($cap, $ctx->activeCapabilities, true)) {
                return false;
            }
        }

        return true;
    }

    /**
     * @param array<string, mixed> $spec
     */
    private function targetMatches(array $spec, PlacementMatchContext $ctx): bool
    {
        $filter = $spec['target_filter'] ?? null;
        if (! is_array($filter)) {
            return true;
        }

        $entityTypes = $filter['entity_types'] ?? null;
        if (! is_array($entityTypes) || $entityTypes === []) {
            return true;
        }

        $targetType = $ctx->entityTypeKey();
        if ($targetType === null) {
            return false;
        }

        foreach ($entityTypes as $allowedType) {
            if (is_string($allowedType) && $allowedType === $targetType) {
                return true;
            }
        }

        return false;
    }

    private function projectSduiPayloadIfPresent(string $placementCode, PlacementMatchContext $ctx): ?string
    {
        if ($ctx->rawSduiPayloadsByCode === null || ! array_key_exists($placementCode, $ctx->rawSduiPayloadsByCode)) {
            return null;
        }

        $raw = $ctx->rawSduiPayloadsByCode[$placementCode];
        if (! is_array($raw)) {
            return null;
        }

        /** @var array<string, mixed> $typedRaw */
        $typedRaw = $raw;

        if ($ctx->fieldPolicy !== null && $this->fieldPolicyEnforcer !== null) {
            if (isset($typedRaw['data']) && is_array($typedRaw['data']) && ! array_is_list($typedRaw['data'])) {
                /** @var array<string, mixed> $dataNode */
                $dataNode = $typedRaw['data'];
                $typedRaw['data'] = $this->fieldPolicyEnforcer->projectRead($ctx->fieldPolicy, $dataNode);
            } elseif (! array_is_list($typedRaw)) {
                $typedRaw = $this->fieldPolicyEnforcer->projectRead($ctx->fieldPolicy, $typedRaw);
            }
        }

        return $this->canonicalizer->canonicalizeValue($typedRaw, true);
    }
}
