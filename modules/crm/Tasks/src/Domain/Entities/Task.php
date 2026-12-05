<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Tasks\Domain\Entities;

use DateTimeImmutable;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Problem\ProblemCategory;
use FlexCrm\Modules\Tasks\Domain\Enums\TaskStatus;
use FlexCrm\Modules\Tasks\Domain\ValueObjects\DurationSeconds;

/**
 * Core Task aggregate (`tasks.tasks` / `tasks.tsk_tasks`).
 * Board card ranks live exclusively in `boards.board_card_positions` (`CF-17`).
 */
final readonly class Task
{
    public DurationSeconds $estimatedSeconds;

    public DurationSeconds $loggedSeconds;

    /**
     * @param array<string, mixed> $customFields
     */
    public function __construct(
        public string $id,
        public string $companyId,
        public string $creatorUserId,
        public string $title,
        public TaskStatus $status = TaskStatus::Open,
        public int $priority = 2,
        public ?string $projectId = null,
        public ?string $sprintId = null,
        public ?string $parentTaskId = null,
        public ?string $stageId = null,
        public ?string $taskTypeId = null,
        public ?string $assigneeUserId = null,
        public string $deptPath = 'root',
        public ?string $description = null,
        public bool $requiresAcceptance = false,
        public ?DateTimeImmutable $plannedStartAt = null,
        public ?DateTimeImmutable $dueAt = null,
        public ?DateTimeImmutable $completedAt = null,
        ?DurationSeconds $estimatedSeconds = null,
        ?DurationSeconds $loggedSeconds = null,
        public array $customFields = [],
        public int $version = 1,
        public int $reworkCount = 0,
        public ?DateTimeImmutable $createdAt = null,
        public ?DateTimeImmutable $updatedAt = null,
    ) {
        $this->estimatedSeconds = $estimatedSeconds ?? DurationSeconds::zero();
        $this->loggedSeconds = $loggedSeconds ?? DurationSeconds::zero();

        if (trim($title) === '') {
            throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'tasks.invalid_title',
                detail: 'Task title must not be empty.',
            );
        }

        if ($priority < 1 || $priority > 4) {
            throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'tasks.invalid_priority',
                detail: 'Task priority must be within 1..4.',
                context: ['priority' => $priority],
            );
        }
    }

    #[\NoDiscard]
    public function statusValue(): string
    {
        return $this->status->value;
    }

    /** @param array<string, mixed>|null $customFields */
    #[\NoDiscard]
    public function withUpdates(
        ?string $title = null,
        ?string $description = null,
        ?int $priority = null,
        ?string $assigneeUserId = null,
        ?string $projectId = null,
        ?string $sprintId = null,
        ?string $stageId = null,
        ?DateTimeImmutable $plannedStartAt = null,
        ?DateTimeImmutable $dueAt = null,
        ?DurationSeconds $estimatedSeconds = null,
        ?array $customFields = null,
    ): self {
        return new self(
            id: $this->id,
            companyId: $this->companyId,
            creatorUserId: $this->creatorUserId,
            title: $title ?? $this->title,
            status: $this->status,
            priority: $priority ?? $this->priority,
            projectId: $projectId ?? $this->projectId,
            sprintId: $sprintId ?? $this->sprintId,
            parentTaskId: $this->parentTaskId,
            stageId: $stageId ?? $this->stageId,
            taskTypeId: $this->taskTypeId,
            assigneeUserId: $assigneeUserId ?? $this->assigneeUserId,
            deptPath: $this->deptPath,
            description: $description ?? $this->description,
            requiresAcceptance: $this->requiresAcceptance,
            plannedStartAt: $plannedStartAt ?? $this->plannedStartAt,
            dueAt: $dueAt ?? $this->dueAt,
            completedAt: $this->completedAt,
            estimatedSeconds: $estimatedSeconds ?? $this->estimatedSeconds,
            loggedSeconds: $this->loggedSeconds,
            customFields: $customFields ?? $this->customFields,
            version: $this->version + 1,
            reworkCount: $this->reworkCount,
            createdAt: $this->createdAt,
            updatedAt: $this->updatedAt,
        );
    }

    #[\NoDiscard]
    public function withStatus(TaskStatus $nextStatus, ?DateTimeImmutable $completedAt = null): self
    {
        return new self(
            id: $this->id,
            companyId: $this->companyId,
            creatorUserId: $this->creatorUserId,
            title: $this->title,
            status: $nextStatus,
            priority: $this->priority,
            projectId: $this->projectId,
            sprintId: $this->sprintId,
            parentTaskId: $this->parentTaskId,
            stageId: $this->stageId,
            taskTypeId: $this->taskTypeId,
            assigneeUserId: $this->assigneeUserId,
            deptPath: $this->deptPath,
            description: $this->description,
            requiresAcceptance: $this->requiresAcceptance,
            plannedStartAt: $this->plannedStartAt,
            dueAt: $this->dueAt,
            completedAt: $nextStatus === TaskStatus::Done ? ($completedAt ?? $this->completedAt) : $this->completedAt,
            estimatedSeconds: $this->estimatedSeconds,
            loggedSeconds: $this->loggedSeconds,
            customFields: $this->customFields,
            version: $this->version + 1,
            reworkCount: $this->reworkCount,
            createdAt: $this->createdAt,
            updatedAt: $this->updatedAt,
        );
    }
}
