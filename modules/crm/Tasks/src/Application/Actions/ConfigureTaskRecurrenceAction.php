<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Tasks\Application\Actions;

use DateTimeImmutable;
use DateTimeZone;
use FlexChassis\Kernel\Identifiers\UuidV7;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Problem\ProblemCategory;
use FlexCrm\Modules\Tasks\Application\Services\RecurrenceMaterializerService;
use FlexCrm\Modules\Tasks\Domain\Contracts\RecurrenceRepository;
use FlexCrm\Modules\Tasks\Domain\Contracts\TaskRepository;
use FlexCrm\Modules\Tasks\Domain\Entities\RecurrenceRule;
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

final readonly class ConfigureTaskRecurrenceInput
{
    public function __construct(
        #[FromRoute('taskId')]
        public string $taskId,
        public string $rrule,
        public string $creatorTimezone,
        public string $anchorLocalDate,
        public string $wallTime = '09:00:00',
        public ?string $untilLocalDate = null,
        public string $catchupPolicy = 'skip_missed',
        public string $status = 'active',
        public ?string $nowUtcIso8601 = null,
    ) {}
}

final readonly class ConfigureTaskRecurrenceOutput
{
    public function __construct(
        public string $ruleId,
        public string $taskId,
        public string $rrule,
        public string $creatorTimezone,
        public ?string $nextOccurrenceUtcIso8601,
        public ?string $wakeupId,
        public int $version,
    ) {}
}

#[Operation(
    id: 'tasks.recurrences.configure',
    mutation: true,
    idempotency: IdempotencyPolicy::REQUIRED_JCS_24H,
    hitl: HitlPolicy::OPTIONAL_ELICITATION,
    summary: 'Configure RFC 5545 RRULE recurrence with creator_timezone and WakeupScheduler',
)]
#[ExposeRest(method: HttpMethod::PUT, path: '/api/v1/tasks/{taskId}/recurrence')]
#[ExposeWire(path: '/internal/v1/tasks/recurrences/configure', allowedCallers: ['crm', 'ai'], mutation: true)]
#[ExposeMcp(
    name: 'tasks_configure_recurrence',
    description: 'Configure RFC 5545 RRULE task recurrence anchored to creator_timezone and schedule delayed WakeupScheduler trigger.',
    readOnlyHint: false,
    destructiveHint: false,
    idempotentHint: true,
)]
#[RequiresEntitlement(appSlot: 'plan:base', featureKey: 'tasks.recurrence.enabled')]
#[RequiresPermission('tasks.task.edit', resourceParam: 'taskId', entityType: 'tasks.task')]
final readonly class ConfigureTaskRecurrenceAction
{
    public function __construct(
        private TaskRepository $tasks,
        private RecurrenceRepository $recurrences,
        private RecurrenceMaterializerService $materializer,
    ) {}

    #[\NoDiscard]
    public function execute(ConfigureTaskRecurrenceInput $in, OperationContext $ctx): ConfigureTaskRecurrenceOutput
    {
        $companyId = $ctx->activeCompanyId?->value ?? throw new DomainProblem(
            category: ProblemCategory::Authorization,
            errorCode: 'tasks.active_company_required',
            detail: 'Configuring task recurrence requires an active company.',
        );

        $taskId = strtolower(trim($in->taskId));
        $task = $this->tasks->findById($companyId, $taskId);
        if ($task === null) {
            throw new DomainProblem(
                category: ProblemCategory::NotFound,
                errorCode: 'tasks.task_not_found',
                detail: sprintf('Task "%s" was not found.', $taskId),
                context: ['task_id' => $taskId],
            );
        }

        if (! in_array($in->catchupPolicy, ['skip_missed', 'create_latest'], true)) {
            throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'tasks.invalid_catchup_policy',
                detail: 'catchup_policy must be "skip_missed" or "create_latest".',
            );
        }

        if (! in_array($in->status, ['active', 'paused', 'archived'], true)) {
            throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'tasks.invalid_recurrence_status',
                detail: 'status must be active, paused, or archived.',
            );
        }

        $existing = $this->recurrences->findByTaskId($companyId, $task->id);
        $rule = new RecurrenceRule(
            id: $existing?->id ?? UuidV7::generate(),
            companyId: $companyId,
            authorUserId: $ctx->actorUserId->value,
            title: $task->title,
            rrule: strtoupper(trim($in->rrule)),
            creatorTimezone: trim($in->creatorTimezone),
            wallTime: trim($in->wallTime),
            anchorLocalDate: trim($in->anchorLocalDate),
            taskId: $task->id,
            projectId: $task->projectId,
            taskTypeId: $task->taskTypeId,
            description: $task->description,
            untilLocalDate: $in->untilLocalDate !== null ? trim($in->untilLocalDate) : null,
            catchupPolicy: $in->catchupPolicy,
            status: $in->status,
            version: $existing !== null ? $existing->version + 1 : 1,
        );

        $nowUtc = $in->nowUtcIso8601 !== null && trim($in->nowUtcIso8601) !== ''
            ? new DateTimeImmutable($in->nowUtcIso8601, new DateTimeZone('UTC'))
            : new DateTimeImmutable('now', new DateTimeZone('UTC'));

        // S05: Validate rule first, persist recurrence intent BEFORE dispatching wakeup side effects.
        $this->materializer->validateRule($rule);
        $saved = $this->recurrences->upsertRule($rule);

        $scheduled = $this->materializer->scheduleNextWakeup(
            rule: $saved,
            nowUtc: $nowUtc,
            correlationId: $ctx->operationId->value,
            ctx: $ctx,
        );

        return new ConfigureTaskRecurrenceOutput(
            ruleId: $saved->id,
            taskId: $task->id,
            rrule: $saved->rrule,
            creatorTimezone: $saved->creatorTimezone,
            nextOccurrenceUtcIso8601: $scheduled['nextOccurrenceUtc']?->format('Y-m-d\TH:i:s\Z'),
            wakeupId: $scheduled['wakeupId'],
            version: $saved->version,
        );
    }
}
