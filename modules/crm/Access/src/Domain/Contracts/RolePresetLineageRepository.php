<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Access\Domain\Contracts;

use FlexCrm\Modules\Access\Domain\Entities\RolePresetLineage;

/**
 * Persistence contract for `access.acc_role_preset_lineage` and preset role synchronization.
 */
interface RolePresetLineageRepository
{
    /**
     * @return array<string, RolePresetLineage> Keyed by `presetKey`
     */
    public function findAllForAccount(string $accountId): array;

    public function findByPresetKey(string $accountId, string $presetKey): ?RolePresetLineage;

    /**
     * @return array<string, array{data_scope: string, field_policy: array<string, mixed>, effect: string}>
     */
    public function existingRoleGrants(string $roleId): array;

    /**
     * Materializes or updates a preset role and applies the computed Three-Way Diff permission grants.
     *
     * @param array<string, array{data_scope: string, field_policy: array<string, mixed>}> $grantsToApply
     */
    public function upsertRoleAndGrants(
        string $accountId,
        string $presetKey,
        string $roleCode,
        string $roleName,
        string $scopeCeiling,
        int $hierarchyRank,
        ?string $requiredAppSlot,
        array $grantsToApply,
    ): string;

    public function saveLineage(RolePresetLineage $lineage): void;
}
