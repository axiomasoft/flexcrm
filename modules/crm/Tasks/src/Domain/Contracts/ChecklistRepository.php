<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Tasks\Domain\Contracts;

use FlexCrm\Modules\Tasks\Domain\Entities\Checklist;
use FlexCrm\Modules\Tasks\Domain\Entities\ChecklistItem;

/**
 * Pure role contract for managing task checklists and DoD completion checks.
 */
interface ChecklistRepository
{
    #[\NoDiscard]
    public function findByTask(string $companyId, string $taskId): Checklist;

    /**
     * @param list<ChecklistItem> $items
     */
    #[\NoDiscard]
    public function saveItems(string $companyId, string $taskId, array $items): Checklist;
}
