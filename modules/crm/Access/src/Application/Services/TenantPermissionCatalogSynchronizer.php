<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Access\Application\Services;

use FlexCrm\Modules\Access\Domain\Contracts\RolePresetLineageRepository;
use FlexCrm\Modules\Access\Domain\Entities\RolePresetLineage;
use FlexCrm\Modules\Access\Domain\ValueObjects\CompiledPermissionCatalog;

/**
 * Three-Way Diff tenant role preset synchronizer (`ADR-N17`, `S05` §1.4).
 *
 * - Merges `plan:base` archetype contributions into the 5 neutral `SystemRoleArchetype` roles.
 * - Materializes standalone vertical/app presets ONLY when their `requiredAppSlot` is in `$installedSlots`.
 * - Respects `customized_keys` so tenant admin customizations are never overwritten.
 * - Never auto-grants new `RiskClass::Critical` permissions to existing non-owner roles on upgrade.
 */
final readonly class TenantPermissionCatalogSynchronizer
{
    public function __construct(
        private RolePresetLineageRepository $lineageRepository,
    ) {}

    /**
     * @param list<string> $installedSlots
     * @return array{
     *     created_roles: list<string>,
     *     updated_roles: list<string>,
     *     skipped_unchanged: list<string>,
     *     skipped_uninstalled_presets: list<string>,
     *     added_permissions: array<string, list<string>>,
     *     skipped_customized_keys: array<string, list<string>>,
     *     skipped_critical_keys: array<string, list<string>>,
     * }
     */
    #[\NoDiscard]
    public function sync(
        string $accountId,
        CompiledPermissionCatalog $catalog,
        array $installedSlots = ['plan:base'],
    ): array {
        $normalizedSlots = array_values(array_unique(array_merge(['plan:base'], $installedSlots)));
        $existingLineageRecords = $this->lineageRepository->findAllForAccount($accountId);

        $createdRoles = [];
        $updatedRoles = [];
        $skippedUnchanged = [];
        $skippedUninstalledPresets = [];
        $addedPermissions = [];
        $skippedCustomizedKeys = [];
        $skippedCriticalKeys = [];

        foreach ($catalog->presets as $presetKey => $preset) {
            $requiredSlot = $preset['required_app_slot'] ?? null;
            if ($requiredSlot !== null && !in_array($requiredSlot, $normalizedSlots, true)) {
                $skippedUninstalledPresets[] = $presetKey;
                continue;
            }

            $lineageRecord = $existingLineageRecords[$presetKey] ?? null;
            $lineage = $lineageRecord !== null ? RolePresetLineage::fromRecord($lineageRecord) : null;
            $effectiveSyncHash = $this->effectiveSyncHash($preset, $catalog, $normalizedSlots);

            if ($lineage !== null && hash_equals($lineage->lastSyncedHash, $effectiveSyncHash)) {
                $skippedUnchanged[] = $presetKey;
                continue;
            }

            $isOwnerArchetype = ($preset['target_archetype'] ?? $presetKey) === CompiledPermissionCatalog::ARCHETYPE_ACCOUNT_OWNER;
            $existingGrants = $lineage !== null
                ? $this->lineageRepository->existingRoleGrants($lineage->roleId)
                : [];

            /** @var array<string, array{data_scope: string, field_policy: array<string, mixed>}> $grantsToApply */
            $grantsToApply = [];
            $addedForPreset = [];
            $customizedForPreset = [];
            $criticalSkippedForPreset = [];

            foreach ($preset['permission_keys'] as $permKey) {
                $entry = $catalog->get($permKey);
                if ($entry === null) {
                    continue;
                }

                if (!in_array($entry->tariffSlot, $normalizedSlots, true)) {
                    continue;
                }

                if ($lineage !== null && $lineage->isCustomized($permKey)) {
                    $customizedForPreset[] = $permKey;
                    continue;
                }

                $isNewPermission = $lineage !== null && !isset($existingGrants[$permKey]);
                if ($isNewPermission && $entry->isCritical() && !$isOwnerArchetype) {
                    $criticalSkippedForPreset[] = $permKey;
                    continue;
                }

                $grantSpec = $preset['grants'][$permKey] ?? [
                    'data_scope' => $preset['scope_ceiling'],
                    'field_policy' => [],
                ];

                $grantsToApply[$permKey] = $grantSpec;
                if ($lineage === null || !isset($existingGrants[$permKey])) {
                    $addedForPreset[] = $permKey;
                }
            }

            $roleId = $this->lineageRepository->upsertRoleAndGrants(
                accountId: $accountId,
                presetKey: $presetKey,
                roleCode: $preset['role_code'],
                roleName: $preset['name'],
                scopeCeiling: $preset['scope_ceiling'],
                hierarchyRank: $preset['hierarchy_rank'],
                requiredAppSlot: $requiredSlot,
                grantsToApply: $grantsToApply,
            );

            $updatedLineage = new RolePresetLineage(
                accountId: $accountId,
                roleId: $roleId,
                presetKey: $presetKey,
                lastSyncedHash: $effectiveSyncHash,
                customizedKeys: $lineage?->customizedKeys ?? [],
                syncedAt: gmdate(DATE_ATOM),
            );
            $this->lineageRepository->saveLineage($updatedLineage->toRecord());

            if ($lineage === null) {
                $createdRoles[] = $presetKey;
            } else {
                $updatedRoles[] = $presetKey;
            }

            if ($addedForPreset !== []) {
                $addedPermissions[$presetKey] = $addedForPreset;
            }
            if ($customizedForPreset !== []) {
                $skippedCustomizedKeys[$presetKey] = $customizedForPreset;
            }
            if ($criticalSkippedForPreset !== []) {
                $skippedCriticalKeys[$presetKey] = $criticalSkippedForPreset;
            }
        }

        return [
            'created_roles' => $createdRoles,
            'updated_roles' => $updatedRoles,
            'skipped_unchanged' => $skippedUnchanged,
            'skipped_uninstalled_presets' => $skippedUninstalledPresets,
            'added_permissions' => $addedPermissions,
            'skipped_customized_keys' => $skippedCustomizedKeys,
            'skipped_critical_keys' => $skippedCriticalKeys,
        ];
    }

    /**
     * @param array{
     *     required_app_slot: ?string,
     *     permission_keys: list<string>,
     *     preset_hash: string
     * } $preset
     * @param list<string> $normalizedSlots
     */
    private function effectiveSyncHash(
        array $preset,
        CompiledPermissionCatalog $catalog,
        array $normalizedSlots,
    ): string {
        $applicableSlots = [];
        $requiredSlot = $preset['required_app_slot'] ?? null;
        if ($requiredSlot !== null && in_array($requiredSlot, $normalizedSlots, true)) {
            $applicableSlots[] = $requiredSlot;
        }

        foreach ($preset['permission_keys'] as $permKey) {
            $entry = $catalog->get($permKey);
            if ($entry !== null && in_array($entry->tariffSlot, $normalizedSlots, true)) {
                $applicableSlots[] = $entry->tariffSlot;
            }
        }

        $applicableSlots = array_values(array_unique($applicableSlots));
        sort($applicableSlots, SORT_STRING);

        return hash('sha256', $preset['preset_hash'].'|'.implode(',', $applicableSlots));
    }
}
