<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Tasks\Application\Actions;

use Closure;
use DateTimeImmutable;
use Exception;
use FlexChassis\Kernel\Identifiers\UuidV7;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Problem\ProblemCategory;
use FlexCrm\Modules\Tasks\Domain\Contracts\TaskRepository;
use FlexCrm\Modules\Tasks\Domain\Entities\Task;
use FlexCrm\Modules\Tasks\Domain\Enums\TaskStatus;
use FlexCrm\Modules\Tasks\Domain\ValueObjects\DurationSeconds;
use FlexCrm\Sdk\Attributes\ExposeMcp;
use FlexCrm\Sdk\Attributes\ExposeRest;
use FlexCrm\Sdk\Attributes\ExposeWire;
use FlexCrm\Sdk\Attributes\HitlPolicy;
use FlexCrm\Sdk\Attributes\HttpMethod;
use FlexCrm\Sdk\Attributes\IdempotencyPolicy;
use FlexCrm\Sdk\Attributes\Operation;
use FlexCrm\Sdk\Attributes\RequiresEntitlement;
use FlexCrm\Sdk\Attributes\RequiresPermission;
use FlexCrm\Sdk\Operations\OperationContext;
use JsonException;

final readonly class CreateTaskInput
{
    public function __construct(
        public string $title,
        public ?string $description = null,
        public int $priority = 2,
        public ?string $projectId = null,
        public ?string $sprintId = null,
        public ?string $stageId = null,
        public ?string $parentTaskId = null,
        public ?string $taskTypeId = null,
        public ?string $assigneeUserId = null,
        public bool $requiresAcceptance = false,
        public ?string $plannedStartAtIso8601 = null,
        public ?string $dueAtIso8601 = null,
        public int|string $estimatedSeconds = 0,
        public ?string $customFieldsJson = null,
    ) {}
}

final readonly class CreateTaskOutput
{
    public function __construct(
        public string $taskId,
        public string $title,
        public string $status,
        public int $priority,
        public ?string $projectId,
        public ?string $assigneeUserId,
        public int $estimatedSeconds,
        public int $version,
    ) {}
}

#[Operation(
    id: 'tasks.tasks.create',
    mutation: true,
    idempotency: IdempotencyPolicy::REQUIRED_JCS_24H,
    hitl: HitlPolicy::OPTIONAL_ELICITATION,
    summary: 'Create a new task in the active company scope',
)]
#[ExposeRest(method: HttpMethod::POST, path: '/api/v1/tasks', successStatus: 201)]
#[ExposeWire(path: '/internal/v1/tasks/tasks/create', allowedCallers: ['crm', 'ai'], mutation: true)]
#[ExposeMcp(
    name: 'tasks_create_task',
    description: 'Create a new task with optional project, sprint, due timestamp, and integer estimated_seconds.',
    readOnlyHint: false,
    destructiveHint: false,
    idempotentHint: true,
)]
#[RequiresEntitlement(appSlot: 'plan:base', featureKey: 'tasks.core.enabled')]
#[RequiresPermission('tasks.task.create')]
final readonly class CreateTaskAction
{
    /**
     * @param (Closure(string, string, array<string, mixed>, OperationContext): void)|null $outboxPublisher
     */
    public function __construct(
        private TaskRepository $tasks,
        private ?Closure $outboxPublisher = null,
        private ?ProjectProjectionAction $projection = null,
    ) {}

    public function withProjection(ProjectProjectionAction $projection): self
    {
        return new self($this->tasks, $this->outboxPublisher, $projection);
    }

    #[\NoDiscard]
    public function execute(CreateTaskInput $in, OperationContext $ctx): CreateTaskOutput
    {
        $companyId = $ctx->activeCompanyId?->value ?? throw new DomainProblem(
            category: ProblemCategory::Authorization,
            errorCode: 'tasks.active_company_required',
            detail: 'Creating a task requires an active company.',
        );

        $estimated = DurationSeconds::fromInput($in->estimatedSeconds);
        $plannedStart = self::parseOptionalTimestamp($in->plannedStartAtIso8601, 'planned_start_at');
        $dueAt = self::parseOptionalTimestamp($in->dueAtIso8601, 'due_at');
        $customFields = self::decodeCustomFields($in->customFieldsJson);

        $task = new Task(
            id: UuidV7::generate(),
            companyId: $companyId,
            creatorUserId: $ctx->actorUserId->value,
            title: trim($in->title),
            status: TaskStatus::Open,
            priority: $in->priority,
            projectId: self::normalizeNullableUuid($in->projectId),
            sprintId: self::normalizeNullableUuid($in->sprintId),
            parentTaskId: self::normalizeNullableUuid($in->parentTaskId),
            stageId: self::normalizeNullableUuid($in->stageId),
            taskTypeId: self::normalizeNullableUuid($in->taskTypeId),
            assigneeUserId: self::normalizeNullableUuid($in->assigneeUserId) ?? $ctx->actorUserId->value,
            deptPath: $ctx->orgScopeLtree ?? 'root',
            description: $in->description,
            requiresAcceptance: $in->requiresAcceptance,
            plannedStartAt: $plannedStart,
            dueAt: $dueAt,
            estimatedSeconds: $estimated,
            loggedSeconds: DurationSeconds::zero(),
            customFields: $customFields,
            version: 1,
        );

        $save = fn () => $this->tasks->create($task);
        $saved = $task->projectId === null ? $save()
            : ($this->projection?->withWrite($companyId, $ctx->actorUserId->value, $task->projectId, $save)
                ?? throw new DomainProblem(ProblemCategory::Authorization, 'tasks.project_unavailable', 'Project owner is unavailable.'));

        if ($this->outboxPublisher !== null) {
            ($this->outboxPublisher)('tasks.task.created.v1', $saved->id, [
                'task_id' => $saved->id,
                'project_id' => $saved->projectId,
                'assignee_user_id' => $saved->assigneeUserId,
                'status' => $saved->status->value,
            ], $ctx);
        }

        return new CreateTaskOutput(
            taskId: $saved->id,
            title: $saved->title,
            status: $saved->status->value,
            priority: $saved->priority,
            projectId: $saved->projectId,
            assigneeUserId: $saved->assigneeUserId,
            estimatedSeconds: $saved->estimatedSeconds->seconds,
            version: $saved->version,
        );
    }

    private static function normalizeNullableUuid(?string $value): ?string
    {
        if ($value === null || trim($value) === '') {
            return null;
        }

        return strtolower(trim($value));
    }

    private static function parseOptionalTimestamp(?string $iso, string $field): ?DateTimeImmutable
    {
        if ($iso === null || trim($iso) === '') {
            return null;
        }

        try {
            return new DateTimeImmutable($iso);
        } catch (Exception) {
            throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'tasks.invalid_timestamp',
                detail: sprintf('Field "%s" must be a valid ISO-8601 timestamp.', $field),
            );
        }
    }

    /**
     * @return array<string, mixed>
     */
    private static function decodeCustomFields(?string $rawJson): array
    {
        if ($rawJson === null || trim($rawJson) === '') {
            return [];
        }

        try {
            $decoded = json_decode($rawJson, true, 16, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'tasks.invalid_custom_fields',
                detail: 'custom_fields_json must be a valid JSON object.',
            );
        }

        if (! is_array($decoded) || ($decoded !== [] && array_is_list($decoded))) {
            throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'tasks.invalid_custom_fields',
                detail: 'custom_fields_json must decode to a JSON object.',
            );
        }

        /** @var array<string, mixed> $decoded */
        return $decoded;
    }
}
