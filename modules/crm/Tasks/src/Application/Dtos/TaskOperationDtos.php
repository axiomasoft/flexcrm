<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Tasks\Application\Dtos;

final readonly class TasksPayloadOutput implements \JsonSerializable
{
    /**
     * @param array<array-key, mixed> $items
     */
    public function __construct(
        public array $items,
    ) {}

    /** @return array<array-key, mixed> */
    public function jsonSerialize(): array
    {
        return $this->items;
    }
}

final readonly class ListTasksInput
{
    public function __construct(
        public ?string $after = null,
    ) {}
}

final readonly class GetTaskInput
{
    public function __construct(
        public string $id,
    ) {}
}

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

final readonly class DeleteTaskInput
{
    public function __construct(
        public string $id,
        public int $version,
    ) {}
}

final readonly class TransitionTaskInput
{
    public function __construct(
        public string $id,
        public ?int $version = null,
        public ?string $rejectReason = null,
    ) {}
}

final readonly class StartTaskTimerInput
{
    public function __construct(
        public string $id,
        public bool $autoStopPrevious = false,
    ) {}
}

final readonly class StopTaskTimerInput
{
    public function __construct(
        public string $id,
    ) {}
}

final readonly class GetTaskKpiPerformanceInput
{
    public function __construct(
        public ?string $from = null,
        public ?string $through = null,
    ) {}
}

final readonly class TaskParticipantInput
{
    public function __construct(
        public string $id,
        public string $userId,
    ) {}
}

final readonly class RemoveTaskParticipantInput
{
    public function __construct(
        public string $id,
        public string $user,
    ) {}
}

final readonly class AddChecklistItemInput
{
    public function __construct(
        public string $id,
        public string $title,
        public int $sortOrder = 0,
    ) {}
}

final readonly class ToggleChecklistItemInput
{
    public function __construct(
        public string $id,
        public string $item,
        public ?bool $isCompleted = null,
    ) {}
}

final readonly class RemoveChecklistItemInput
{
    public function __construct(
        public string $id,
        public string $item,
    ) {}
}
