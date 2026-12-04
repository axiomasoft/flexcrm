<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Tasks\Application\Actions;

use Closure;
use DateTimeImmutable;
use Exception;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Problem\ProblemCategory;
use FlexCrm\Modules\Tasks\Domain\Contracts\TaskRepository;
use FlexCrm\Modules\Tasks\Domain\ValueObjects\DurationSeconds;
use FlexCrm\Sdk\Attributes\ExposeMcp;
use FlexCrm\Sdk\Attributes\ExposeRest;
use FlexCrm\Sdk\Attributes\ExposeWire;
use FlexCrm\Sdk\Attributes\FromRoute;
use FlexCrm\Sdk\Attributes\HitlPolicy;
use FlexCrm\Sdk\Attributes\HttpMethod;
use FlexCrm\Sdk\Attributes\IdempotencyPolicy;
use FlexCrm\Sdk\Attributes\Operation;
use FlexCrm\Sdk\Attributes\RequiresEntitlement;
use FlexCrm\Sdk\Attributes\RequiresPermission;
use FlexCrm\Sdk\Operations\OperationContext;
use JsonException;

final readonly class UpdateTaskInput
{
    public function __construct(
        #[FromRoute('taskId')]
        public string $taskId,
        public int $expectedVersion,
        public ?string $title = null,
        public ?string $description = null,
        public ?int $priority = null,
        public ?string $projectId = null,
        public ?string $sprintId = null,
        public ?string $stageId = null,
        public ?string $assigneeUserId = null,
        public ?string $plannedStartAtIso8601 = null,
        public ?string $dueAtIso8601 = null,
        public int|string|null $estimatedSeconds = null,
        public ?string $customFieldsJson = null,
    ) {}
}

final readonly class UpdateTaskOutput
{
    public function __construct(
        public string $taskId,
        public string $title,
        public string $status,
        public int $priority,
        public ?string $assigneeUserId,
        public int $estimatedSeconds,
        public int $version,
    ) {}
}

#[Operation(
    id: 'tasks.tasks.update',
    mutation: true,
    idempotency: IdempotencyPolicy::REQUIRED_JCS_24H,
    hitl: HitlPolicy::OPTIONAL_ELICITATION,
    summary: 'Update task attributes under OCC If-Match version guard',
)]
#[ExposeRest(method: HttpMethod::PATCH, path: '/api/v1/tasks/{taskId}')]
#[ExposeWire(path: '/internal/v1/tasks/tasks/update', allowedCallers: ['crm', 'ai'], mutation: true)]
#[ExposeMcp(
    name: 'tasks_update_task',
    description: 'Update task fields under optimistic concurrency control (expected_version / If-Match).',
    readOnlyHint: false,
    destructiveHint: false,
    idempotentHint: true,
)]
#[RequiresEntitlement(appSlot: 'plan:base', featureKey: 'tasks.core.enabled')]
#[RequiresPermission('tasks.task.edit', resourceParam: 'taskId', entityType: 'tasks.task')]
final readonly class UpdateTaskAction
{
    /**
     * @param (Closure(string, string, array<string, mixed>, OperationContext): void)|null $outboxPublisher
     */
    public function __construct(
        private TaskRepository $tasks,
        private ?Closure $outboxPublisher = null,
    ) {}

    #[\NoDiscard]
    public function execute(UpdateTaskInput $in, OperationContext $ctx): UpdateTaskOutput
    {
        $companyId = $ctx->activeCompanyId?->value ?? throw new DomainProblem(
            category: ProblemCategory::Authorization,
            errorCode: 'tasks.active_company_required',
            detail: 'Updating a task requires an active company.',
        );

        $taskId = strtolower(trim($in->taskId));
        $existing = $this->tasks->findById($companyId, $taskId, forUpdate: true);
        if ($existing === null) {
            throw new DomainProblem(
                category: ProblemCategory::NotFound,
                errorCode: 'tasks.task_not_found',
                detail: sprintf('Task "%s" was not found.', $taskId),
                context: ['task_id' => $taskId],
            );
        }

        if ($existing->version !== $in->expectedVersion) {
            throw new DomainProblem(
                category: ProblemCategory::Conflict,
                errorCode: 'tasks.version_conflict',
                detail: sprintf('Task "%s" version conflict: expected v%d, actual v%d.', $taskId, $in->expectedVersion, $existing->version),
                context: [
                    'task_id' => $taskId,
                    'expected_version' => $in->expectedVersion,
                    'actual_version' => $existing->version,
                ],
            );
        }

        $estimated = $in->estimatedSeconds !== null ? DurationSeconds::fromInput($in->estimatedSeconds) : null;
        $plannedStart = self::parseOptionalTimestamp($in->plannedStartAtIso8601, 'planned_start_at');
        $dueAt = self::parseOptionalTimestamp($in->dueAtIso8601, 'due_at');
        $customFields = $in->customFieldsJson !== null ? self::decodeCustomFields($in->customFieldsJson) : null;

        $candidate = $existing->withUpdates(
            title: $in->title !== null ? trim($in->title) : null,
            description: $in->description,
            priority: $in->priority,
            assigneeUserId: $in->assigneeUserId !== null ? strtolower(trim($in->assigneeUserId)) : null,
            projectId: $in->projectId !== null ? strtolower(trim($in->projectId)) : null,
            sprintId: $in->sprintId !== null ? strtolower(trim($in->sprintId)) : null,
            stageId: $in->stageId !== null ? strtolower(trim($in->stageId)) : null,
            plannedStartAt: $plannedStart,
            dueAt: $dueAt,
            estimatedSeconds: $estimated,
            customFields: $customFields,
        );

        $saved = $this->tasks->updateWithOcc($candidate, $in->expectedVersion);

        if ($this->outboxPublisher !== null) {
            ($this->outboxPublisher)('tasks.task.updated.v1', $saved->id, [
                'task_id' => $saved->id,
                'version' => $saved->version,
            ], $ctx);
        }

        return new UpdateTaskOutput(
            taskId: $saved->id,
            title: $saved->title,
            status: $saved->status->value,
            priority: $saved->priority,
            assigneeUserId: $saved->assigneeUserId,
            estimatedSeconds: $saved->estimatedSeconds->seconds,
            version: $saved->version,
        );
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
    private static function decodeCustomFields(string $rawJson): array
    {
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
