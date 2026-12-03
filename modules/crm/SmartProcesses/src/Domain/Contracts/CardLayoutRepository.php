<?php

declare(strict_types=1);

namespace FlexCrm\Modules\SmartProcesses\Domain\Contracts;

/**
 * Persistence contract for `smart_process.card_layouts` (`UNIQUE NULLS NOT DISTINCT`).
 *
 * @phpstan-type CardLayoutRow array{
 *     id: string,
 *     company_id: string,
 *     entity_type: string,
 *     pipeline_id: ?string,
 *     active_role_id: ?string,
 *     tabs_schema: list<array<string, mixed>>,
 *     kanban_preview_fields: list<string>,
 *     quick_create_fields: list<string>,
 *     guest_safe_fields: list<string>,
 *     updated_at: string
 * }
 */
interface CardLayoutRepository
{
    /**
     * Deterministic profile resolution order:
     * 1. (pipeline_id, active_role_id)
     * 2. (pipeline_id, NULL)
     * 3. (NULL, active_role_id)
     * 4. (NULL, NULL)
     *
     * @return CardLayoutRow|null
     */
    public function findBestMatch(
        string $companyId,
        string $entityType,
        ?string $pipelineId,
        ?string $activeRoleId,
    ): ?array;

    /**
     * @param CardLayoutRow $layout
     * @return CardLayoutRow
     */
    public function upsert(array $layout): array;

    /**
     * @return list<CardLayoutRow>
     */
    public function listForEntityType(string $companyId, string $entityType): array;
}
