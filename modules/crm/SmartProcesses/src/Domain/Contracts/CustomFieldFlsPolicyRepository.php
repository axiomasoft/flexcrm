<?php

declare(strict_types=1);

namespace FlexCrm\Modules\SmartProcesses\Domain\Contracts;

/**
 * Persistence contract for `smart_process.custom_field_fls_policies` (4-contour FLS per role).
 *
 * @phpstan-type CustomFieldFlsPolicyRow array{
 *     id: string,
 *     company_id: string,
 *     entity_type_key: string,
 *     field_uid: string,
 *     role_id: string,
 *     read_access: string,
 *     write_access: string,
 *     query_access: string,
 *     export_mcp_rag_access: string,
 *     mask_strategy: ?string
 * }
 */
interface CustomFieldFlsPolicyRepository
{
    /**
     * @return list<CustomFieldFlsPolicyRow>
     */
    public function listForEntityAndRole(string $companyId, string $entityTypeKey, string $roleId): array;

    /**
     * @return list<CustomFieldFlsPolicyRow>
     */
    public function listForEntity(string $companyId, string $entityTypeKey): array;

    /**
     * @param CustomFieldFlsPolicyRow $policy
     * @return CustomFieldFlsPolicyRow
     */
    public function upsertPolicy(array $policy): array;
}
