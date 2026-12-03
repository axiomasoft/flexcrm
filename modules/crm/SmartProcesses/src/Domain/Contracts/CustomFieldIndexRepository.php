<?php

declare(strict_types=1);

namespace FlexCrm\Modules\SmartProcesses\Domain\Contracts;

/**
 * Persistence contract for synchronous leakproof sidecar tables:
 * - `smart_process.custom_field_index_entries`
 * - `smart_process.custom_field_unique_values`
 * - `smart_process.custom_field_entity_refs`
 *
 * @phpstan-type SidecarIndexEntry array{
 *     field_uid: string,
 *     array_ord: int,
 *     val_text: ?string,
 *     val_num: ?int,
 *     val_decimal: ?string,
 *     currency_code: ?string,
 *     val_ts: ?string,
 *     val_range: ?string,
 *     val_uuid: ?string,
 *     val_bool: ?bool
 * }
 * @phpstan-type SidecarUniqueValue array{
 *     field_uid: string,
 *     norm_hash_hex: string
 * }
 * @phpstan-type SidecarEntityRef array{
 *     field_uid: string,
 *     target_entity_type: string,
 *     target_entity_id: string
 * }
 * @phpstan-type SidecarFilterSpec array{
 *     field_uid: string,
 *     column: string,
 *     operator: string,
 *     value: string|int|bool|null,
 *     currency_code?: ?string
 * }
 * @phpstan-type SidecarSortSpec array{
 *     field_uid: string,
 *     column: string,
 *     direction: string
 * }
 */
interface CustomFieldIndexRepository
{
    /**
     * @param list<SidecarIndexEntry> $entries
     */
    public function replaceEntriesForEntity(
        string $companyId,
        string $entityTypeKey,
        string $entityId,
        array $entries,
    ): void;

    /**
     * Replaces unique hashes for an entity; throws DomainProblem('smart_process.unique_field_violation', 409)
     * if another entity in the same company/type/field already owns the same SHA-256 norm_hash.
     *
     * @param list<SidecarUniqueValue> $uniqueValues
     */
    public function replaceUniqueValuesForEntity(
        string $companyId,
        string $entityTypeKey,
        string $entityId,
        array $uniqueValues,
    ): void;

    /**
     * @param list<SidecarEntityRef> $refs
     */
    public function replaceEntityRefsForEntity(
        string $companyId,
        string $sourceEntityType,
        string $sourceEntityId,
        array $refs,
    ): void;

    public function purgeForEntity(string $companyId, string $entityTypeKey, string $entityId): void;

    /**
     * Leakproof typed sidecar search strictly against `smart_process.custom_field_index_entries`.
     * Never casts JSONB (`custom_fields->>`) inside WHERE or ORDER BY.
     *
     * @param list<SidecarFilterSpec> $filters
     * @param SidecarSortSpec|null $sort
     * @return array{ids: list<string>, total: int}
     */
    public function searchEntityIds(
        string $companyId,
        string $entityTypeKey,
        array $filters,
        ?array $sort,
        int $limit,
        int $offset = 0,
    ): array;

    /**
     * Reverse lookup of source entities referencing a given target entity via `entity_ref` custom fields.
     *
     * @return list<array{source_entity_type: string, source_entity_id: string, field_uid: string}>
     */
    public function findSourceEntityRefsByTarget(
        string $companyId,
        string $targetEntityType,
        string $targetEntityId,
        ?string $fieldUid = null,
    ): array;
}
