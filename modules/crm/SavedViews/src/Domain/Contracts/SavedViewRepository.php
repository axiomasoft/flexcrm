<?php

declare(strict_types=1);

namespace FlexCrm\Modules\SavedViews\Domain\Contracts;

use FlexCrm\Modules\SavedViews\Domain\Entities\SavedView;
use FlexCrm\Sdk\Entity\EntityTypeKey;

/**
 * Persistence contract for `views.saved_views` with OCC and InitPlan RLS.
 */
interface SavedViewRepository
{
    public function findById(string $viewId): ?SavedView;

    /**
     * @return list<SavedView>
     */
    public function listVisible(
        ?EntityTypeKey $entityType = null,
        ?string $afterId = null,
        int $limit = 50,
    ): array;

    public function insert(SavedView $view): SavedView;

    public function updateWithOcc(SavedView $view, int $expectedVersion): SavedView;

    public function delete(string $viewId): bool;
}
