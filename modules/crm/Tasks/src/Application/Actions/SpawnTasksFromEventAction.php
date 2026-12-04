<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Tasks\Application\Actions;

use DateTimeImmutable;
use Exception;
use FlexChassis\Kernel\Identifiers\UuidV7;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Problem\ProblemCategory;
use FlexCrm\Modules\Tasks\Application\Services\WorkdayScheduleMathService;
use FlexCrm\Modules\Tasks\Domain\Contracts\TaskRepository;
use FlexCrm\Modules\Tasks\Domain\Entities\Task;
use FlexCrm\Modules\Tasks\Domain\Enums\TaskStatus;
use FlexCrm\Modules\Tasks\Domain\ValueObjects\DurationSeconds;
use FlexCrm\Sdk\Operations\OperationContext;

final readonly class SpawnTaskSpecInput
{
    public function __construct(
        public string $title,
        public ?string $assigneeUserId = null,
        public int $relativeOffsetWorkdays = 0,
        public int $estimatedSeconds = 0,
        public ?string $projectId = null,
    ) {}
}

final readonly class SpawnTasksFromEventInput
{
    /**
     * @param list<SpawnTaskSpecInput> $tasks
     */
    public function __construct(
        public string $eventId,
        public string $eventType,
        public string $anchorAtIso8601,
        public ?string $projectId = null,
        public ?string $sourceEntityId = null,
        public ?string $defaultAssigneeUserId = null,
        public array $tasks = [],
    ) {}
}

final readonly class SpawnTasksFromEventOutput
{
    /**
     * @param list<string> $spawnedTaskIds
     */
    public function __construct(
        public string $eventId,
        public string $eventType,
        public array $spawnedTaskIds,
    ) {}
}

/**
 * Idempotent event consumer handling `sales.deal.won.v1` and `tasks.spawn_requested.v1`
 * via PG 19 `INSERT ... ON CONFLICT DO SELECT` (`tasks.tsk_spawn_receipts`).
 */
final readonly class SpawnTasksFromEventAction
{
    public const array SUPPORTED_EVENTS = [
        'sales.deal.won.v1',
        'tasks.spawn_requested.v1',
    ];

    public function __construct(
        private TaskRepository $tasks,
        private WorkdayScheduleMathService $scheduleMath,
    ) {}

    #[\NoDiscard]
    public function execute(SpawnTasksFromEventInput $in, OperationContext $ctx): SpawnTasksFromEventOutput
    {
        $companyId = ($ctx->activeCompanyId ?? throw new DomainProblem(
            category: ProblemCategory::Authorization,
            errorCode: 'tasks.active_company_required',
            detail: 'Spawning tasks from event requires an active company.',
        ))->value;

        if (! in_array($in->eventType, self::SUPPORTED_EVENTS, true)) {
            throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'tasks.unsupported_spawn_event',
                detail: sprintf('Unsupported spawn event type "%s".', $in->eventType),
            );
        }

        try {
            $anchor = new DateTimeImmutable($in->anchorAtIso8601);
        } catch (Exception) {
            throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'tasks.invalid_timestamp',
                detail: 'anchor_at_iso8601 must be a valid ISO-8601 timestamp.',
            );
        }

        $specs = $in->tasks;
        if ($specs === []) {
            $specs = [
                new SpawnTaskSpecInput(
                    title: $in->eventType === 'sales.deal.won.v1'
                        ? 'Fulfill won deal onboarding'
                        : 'Process spawned task request',
                    assigneeUserId: $in->defaultAssigneeUserId ?? $ctx->actorUserId->value,
                    relativeOffsetWorkdays: 1,
                    estimatedSeconds: 3600,
                    projectId: $in->projectId,
                ),
            ];
        }

        $toCreate = [];
        foreach ($specs as $spec) {
            $dueAt = $this->scheduleMath->addWorkDays($companyId, $anchor, max(0, $spec->relativeOffsetWorkdays), $ctx->deadlineMonotonicNs);
            $toCreate[] = new Task(
                id: UuidV7::generate(),
                companyId: $companyId,
                creatorUserId: $ctx->actorUserId->value,
                title: trim($spec->title),
                status: TaskStatus::Open,
                priority: 2,
                projectId: $spec->projectId ?? $in->projectId,
                assigneeUserId: $spec->assigneeUserId ?? $in->defaultAssigneeUserId ?? $ctx->actorUserId->value,
                deptPath: $ctx->orgScopeLtree ?? 'root',
                plannedStartAt: $anchor,
                dueAt: $dueAt,
                estimatedSeconds: DurationSeconds::fromInt(max(0, $spec->estimatedSeconds)),
                customFields: [
                    'source_event_id' => $in->eventId,
                    'source_event_type' => $in->eventType,
                    'source_entity_id' => $in->sourceEntityId,
                ],
            );
        }

        $spawnedIds = $this->tasks->spawnFromEventIdempotent(
            companyId: $companyId,
            eventId: strtolower(trim($in->eventId)),
            tasksToCreate: $toCreate,
        );

        return new SpawnTasksFromEventOutput(
            eventId: strtolower(trim($in->eventId)),
            eventType: $in->eventType,
            spawnedTaskIds: $spawnedIds,
        );
    }
}
