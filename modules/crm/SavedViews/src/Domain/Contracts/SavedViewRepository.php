<?php

declare(strict_types=1);

namespace FlexCrm\Modules\SavedViews\Domain\Contracts;

use DateTimeImmutable;
use FlexCrm\Sdk\Entity\EntityTypeKey;

/**
 * Persistence contract for `views.saved_views` with OCC and InitPlan RLS.
 *
 * @phpstan-type SavedViewRecord array{
 *     id: string,
 *     company_id: string,
 *     entity_type: string,
 *     owner_user_id: string,
 *     title: string,
 *     view_type: string,
 *     visibility: string,
 *     creator_timezone: string,
 *     filter_ast: array<string, mixed>,
 *     sort_spec: list<array<string, mixed>>,
 *     display_fields: list<string>,
 *     version: int,
 *     created_at: DateTimeImmutable,
 *     updated_at: DateTimeImmutable
 * }
 */
interface SavedViewRepository
{
    /**
     * @return SavedViewRecord|null
     */
    public function findById(string $viewId): ?array;

    /**
     * @return list<SavedViewRecord>
     */
    public function listVisible(
        ?EntityTypeKey $entityType = null,
        ?string $afterId = null,
        int $limit = 50,
    ): array;

    /**
     * @param SavedViewRecord $view
     * @return SavedViewRecord
     */
    public function insert(array $view): array;

    /**
     * @param SavedViewRecord $view
     * @return SavedViewRecord
     */
    public function updateWithOcc(array $view, int $expectedVersion): array;

    public function delete(string $viewId): bool;
}
