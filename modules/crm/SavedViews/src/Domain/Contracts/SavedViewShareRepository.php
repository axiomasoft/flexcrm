<?php

declare(strict_types=1);

namespace FlexCrm\Modules\SavedViews\Domain\Contracts;

use FlexCrm\Modules\SavedViews\Domain\Entities\SavedViewShare;

/**
 * Persistence contract for `views.saved_view_shares` and `views.saved_view_pins`.
 */
interface SavedViewShareRepository
{
    /**
     * @return list<SavedViewShare>
     */
    public function findByViewId(string $savedViewId): array;

    /**
     * Replaces sharing rules for a saved view inside the active transaction.
     *
     * @param list<SavedViewShare> $shares
     * @return list<SavedViewShare>
     */
    public function replaceShares(string $savedViewId, string $companyId, array $shares): array;
}
