<?php

declare(strict_types=1);

namespace FlexCrm\Modules\SavedViews\Domain\Contracts;

/**
 * Persistence contract for `views.saved_view_shares` and `views.saved_view_pins`.
 *
 * @phpstan-type SavedViewShareRecord array{
 *     id: string,
 *     saved_view_id: string,
 *     company_id: string,
 *     target_kind: string,
 *     target_ref: string,
 *     can_edit: bool
 * }
 */
interface SavedViewShareRepository
{
    /**
     * @return list<SavedViewShareRecord>
     */
    public function findByViewId(string $savedViewId): array;

    /**
     * Replaces sharing rules for a saved view inside the active transaction.
     *
     * @param list<SavedViewShareRecord> $shares
     * @return list<SavedViewShareRecord>
     */
    public function replaceShares(string $savedViewId, string $companyId, array $shares): array;
}
