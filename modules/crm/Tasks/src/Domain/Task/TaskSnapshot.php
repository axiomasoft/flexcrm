<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Tasks\Domain\Task;

use DateTimeImmutable;

final readonly class TaskSnapshot
{
    /** @param list<string> $coassigneeIds */
    public function __construct(
        public string $id,
        public string $companyId,
        public string $authorId,
        public string $assigneeId,
        public string $status,
        public bool $requiresAcceptance,
        public int $version,
        public ?DateTimeImmutable $dueAt = null,
        public ?DateTimeImmutable $overdueAt = null,
        public ?string $departmentId = null,
        public ?string $projectId = null,
        public ?string $stageId = null,
        public array $coassigneeIds = [],
        public ?string $groupId = null,
    ) {}

    /** @return array<string, mixed> */
    public function accessFacts(): array
    {
        return [
            'company_id' => $this->companyId, 'owner_id' => $this->assigneeId,
            'author_id' => $this->authorId, 'assignee_id' => $this->assigneeId,
            'department_id' => $this->departmentId, 'coassignee_ids' => $this->coassigneeIds,
            'pipeline_id' => $this->projectId, 'stage' => $this->stageId, 'group_id' => $this->groupId,
        ];
    }

    public function isClosed(): bool
    {
        return in_array($this->status, ['done', 'cancelled'], true);
    }
}
