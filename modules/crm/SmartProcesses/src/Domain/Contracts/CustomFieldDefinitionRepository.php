<?php

declare(strict_types=1);

namespace FlexCrm\Modules\SmartProcesses\Domain\Contracts;

/**
 * Persistence contract for `smart_process.custom_field_definitions` and `smart_process.custom_field_options`.
 *
 * @phpstan-type CustomFieldOptionRow array{
 *     id: string,
 *     company_id: string,
 *     field_definition_id: string,
 *     option_key: string,
 *     label: string,
 *     sort_order: int
 * }
 * @phpstan-type CustomFieldDefinitionRow array{
 *     id: string,
 *     company_id: string,
 *     entity_type_key: string,
 *     field_uid: string,
 *     field_slug: string,
 *     field_type: string,
 *     decimal_scale: ?int,
 *     dictionary_id: ?string,
 *     formula_ast: ?array<string, mixed>,
 *     is_indexed: bool,
 *     is_unique: bool,
 *     is_required: bool,
 *     config_json: array<string, mixed>,
 *     options: list<CustomFieldOptionRow>
 * }
 */
interface CustomFieldDefinitionRepository
{
    /**
     * @return list<CustomFieldDefinitionRow>
     */
    public function listByEntityType(string $companyId, string $entityTypeKey): array;

    /**
     * @return CustomFieldDefinitionRow|null
     */
    public function findByUid(string $companyId, string $entityTypeKey, string $fieldUid): ?array;

    /**
     * @return CustomFieldDefinitionRow|null
     */
    public function findBySlug(string $companyId, string $entityTypeKey, string $fieldSlug): ?array;

    public function countIndexed(string $companyId, string $entityTypeKey): int;

    public function countUnique(string $companyId, string $entityTypeKey): int;

    /**
     * Persists a custom field definition and replaces its inline options (0 runtime DDL).
     *
     * @param CustomFieldDefinitionRow $definition
     * @param list<array{option_key: string, label: string, sort_order: int}> $options
     * @return CustomFieldDefinitionRow
     */
    public function upsertDefinition(array $definition, array $options = []): array;

    /**
     * @return list<CustomFieldOptionRow>
     */
    public function listOptions(string $companyId, string $fieldDefinitionId): array;
}
