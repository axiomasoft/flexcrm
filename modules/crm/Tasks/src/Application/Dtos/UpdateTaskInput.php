<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Tasks\Application\Dtos;

final readonly class UpdateTaskInput
{
    /**
     * @param array<string, mixed>|null $customData
     * @param list<string> $providedFields
     */
    public function __construct(
        public string $id,
        public int $version,
        public ?string $title = null,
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
