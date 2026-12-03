<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Access\Domain\Contracts;

/**
 * Persistence contract for `access.acc_role_preset_lineage` and preset role synchronization.
 *
 * @phpstan-type RolePresetLineageRecord array{
 *     account_id: string,
 *     role_id: string,
 *     preset_key: string,
 *     last_synced_hash: string,
 *     customized_keys: list<string>,
 *     synced_at: string
 * }
 */
interface RolePresetLineageRepository
{
    /**
     * @return array<string, RolePresetLineageRecord> Keyed by `preset_key`
     */
    public function findAllForAccount(string $accountId): array;

    /**
     * @return RolePresetLineageRecord|null
     */
    public function findByPresetKey(string $accountId, string $presetKey): ?array;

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

    /**
     * @param RolePresetLineageRecord $lineage
     */
    public function saveLineage(array $lineage): void;
}
