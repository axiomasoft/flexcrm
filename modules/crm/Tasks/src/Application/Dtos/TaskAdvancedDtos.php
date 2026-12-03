<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Tasks\Application\Dtos;

final readonly class CreateTaskDependencyInput
{
    public function __construct(
        public string $id,
        public string $successorTaskId,
        public string $dependencyType,
        public int $lagMinutes = 0,
    ) {}
}

final readonly class DeleteTaskDependencyInput
{
    public function __construct(
        public string $id,
        public string $successor,
    ) {}
}

final readonly class CreateTaskRecurrenceInput
{
    public function __construct(
        public string $title,
        public string $rfc5545Rrule,
        public string $tzName,
        public string $wallTime,
        public string $anchorLocalDate,
        public string $catchupPolicy,
        public ?string $description = null,
        public ?string $projectId = null,
        public ?string $taskTypeId = null,
        public ?string $untilLocalDate = null,
    ) {}
}

final readonly class GetTaskRecurrenceInput
{
    public function __construct(
        public string $id,
    ) {}
}

final readonly class UpdateTaskRecurrenceInput
{
    /**
     * @param array<string, mixed>|null $futureTemplate
     */
    public function __construct(
        public string $id,
        public int $ruleVersion,
        public ?string $status = null,
        public ?array $futureTemplate = null,
    ) {}
}

final readonly class DeleteTaskRecurrenceInput
{
    public function __construct(
        public string $id,
        public int $ruleVersion,
    ) {}
}

final readonly class TaskTemplateIntraDependencyInput
{
    public function __construct(
        public string $predecessorNodeKey,
        public string $dependencyType = 'FS',
        public int $lagMinutes = 0,
    ) {}
}

final readonly class TaskTemplateNodeInput
{
    /**
     * @param list<TaskTemplateIntraDependencyInput> $intraDependenciesJson
     */
    public function __construct(
        public string $nodeKey,
        public string $title,
        public ?string $parentNodeKey = null,
        public ?int $relativeStartOffsetMin = null,
        public ?int $relativeDueOffsetMin = null,
        public string $calendarMode = 'calendar',
        public array $intraDependenciesJson = [],
    ) {}
}

final readonly class CreateTaskTemplateInput
{
    /**
     * @param list<array<string, mixed>> $nodes
     */
    public function __construct(
        public string $title,
        public array $nodes,
    ) {}
}

final readonly class GetTaskTemplateInput
{
    public function __construct(
        public string $id,
    ) {}
}

final readonly class UpdateTaskTemplateInput
{
    /**
     * @param list<array<string, mixed>> $nodes
     */
    public function __construct(
        public string $id,
        public int $version,
        public string $title,
        public array $nodes,
    ) {}
}

final readonly class DeleteTaskTemplateInput
{
    public function __construct(
        public string $id,
    ) {}
}

final readonly class InstantiateTaskTemplateInput
{
    public function __construct(
        public string $id,
        public string $projectId,
        public string $anchorAt,
    ) {}
}
