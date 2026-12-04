<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Tasks\Domain\Entities;

use DateTimeImmutable;

/**
 * Individual checklist / DoD item belonging to a task (`tasks.tsk_checklist_items`).
 */
final readonly class ChecklistItem
{
    public function __construct(
        public string $id,
        public string $companyId,
        public string $taskId,
        public string $title,
        public bool $isCompleted = false,
        public bool $isMandatory = true,
        public ?string $completedByUserId = null,
        public ?DateTimeImmutable $completedAt = null,
        public int $sortOrder = 0,
    ) {}
}
