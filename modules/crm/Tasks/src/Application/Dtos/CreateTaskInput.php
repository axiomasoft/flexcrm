<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Tasks\Application\Dtos;

final readonly class CreateTaskInput
{
    /**
     * @param array<string, mixed>|null $customData
     * @param list<string> $providedFields
     */
    public function __construct(
        public string $title,
        public ?string $assigneeId = null,
        public ?string $description = null,
        public ?string $projectId = null,
        public ?string $stageId = null,
        public ?string $sprintId = null,
        public ?string $taskTypeId = null,
        public ?string $parentTaskId = null,
        public ?string $departmentId = null,
        public ?bool $requiresAcceptance = null,
        public ?string $dueAt = null,
        public ?array $customData = null,
        public array $providedFields = [],
    ) {}
}
