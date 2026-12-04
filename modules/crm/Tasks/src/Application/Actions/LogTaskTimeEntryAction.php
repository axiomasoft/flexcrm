<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Tasks\Application\Actions;

use Closure;
use DateTimeImmutable;
use DateTimeZone;
use FlexChassis\Kernel\Identifiers\UuidV7;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Problem\ProblemCategory;
use FlexCrm\Modules\Tasks\Domain\Contracts\TaskRepository;
use FlexCrm\Modules\Tasks\Domain\Contracts\TimeEntryRepository;
use FlexCrm\Modules\Tasks\Domain\Entities\TimeEntry;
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

final readonly class LogTaskTimeEntryInput
{
    public function __construct(
        #[FromRoute('taskId')]
        public string $taskId,
        public int|string $durationSeconds,
        public ?string $loggedOnDate = null,
        public ?string $note = null,
    ) {}
}

final readonly class LogTaskTimeEntryOutput
{
    public function __construct(
        public string $timeEntryId,
        public string $taskId,
        public string $userId,
        public int $durationSeconds,
        public string $loggedOnDate,
    ) {}
}

#[Operation(
    id: 'tasks.time_entries.log',
    mutation: true,
    idempotency: IdempotencyPolicy::REQUIRED_JCS_24H,
    hitl: HitlPolicy::OPTIONAL_ELICITATION,
    summary: 'Log task time spent strictly in whole integer seconds (DurationSeconds)',
)]
#[ExposeRest(method: HttpMethod::POST, path: '/api/v1/tasks/{taskId}/time-entries', successStatus: 201)]
#[ExposeWire(path: '/internal/v1/tasks/time-entries/log', allowedCallers: ['crm', 'ai'], mutation: true)]
#[ExposeMcp(
    name: 'tasks_log_time_entry',
    description: 'Log time spent on a task strictly in whole integer seconds (fractional/float values rejected).',
    readOnlyHint: false,
    destructiveHint: false,
    idempotentHint: true,
)]
#[RequiresEntitlement(appSlot: 'plan:base', featureKey: 'tasks.core.enabled')]
#[RequiresPermission('tasks.time.log', resourceParam: 'taskId', entityType: 'tasks.task')]
final readonly class LogTaskTimeEntryAction
{
    /**
     * @param (Closure(string, string, array<string, mixed>, OperationContext): void)|null $outboxPublisher
     */
    public function __construct(
        private TaskRepository $tasks,
        private TimeEntryRepository $entries,
        private ?Closure $outboxPublisher = null,
    ) {}

    #[\NoDiscard]
    public function execute(LogTaskTimeEntryInput $in, OperationContext $ctx): LogTaskTimeEntryOutput
    {
        $companyId = $ctx->activeCompanyId?->value ?? throw new DomainProblem(
            category: ProblemCategory::Authorization,
            errorCode: 'tasks.active_company_required',
            detail: 'Logging task time requires an active company.',
        );

        $duration = DurationSeconds::fromInput($in->durationSeconds);
        if ($duration->isZero()) {
            throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'tasks.invalid_duration',
                detail: 'Logged duration_seconds must be > 0 integer seconds.',
            );
        }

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

        $utc = new DateTimeZone('UTC');
        $now = new DateTimeImmutable('now', $utc);
        $loggedOn = $in->loggedOnDate !== null && trim($in->loggedOnDate) !== ''
            ? trim($in->loggedOnDate)
            : $now->format('Y-m-d');

        if (preg_match('/\A[0-9]{4}-[0-9]{2}-[0-9]{2}\z/', $loggedOn) !== 1) {
            throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'tasks.invalid_date',
                detail: 'logged_on_date must be formatted as YYYY-MM-DD.',
            );
        }

        $entry = new TimeEntry(
            id: UuidV7::generate(),
            companyId: $companyId,
            taskId: $task->id,
            userId: $ctx->actorUserId->value,
            durationSeconds: $duration,
            loggedOn: $loggedOn,
            source: 'manual',
            startedAt: $now->modify('-'.$duration->seconds.' seconds'),
            stoppedAt: $now,
            note: $in->note,
        );

        $saved = $this->entries->recordEntry($entry);

        if ($this->outboxPublisher !== null) {
            ($this->outboxPublisher)('tasks.timelog.added.v1', $task->id, [
                'time_entry_id' => $saved->id,
                'task_id' => $task->id,
                'user_id' => $saved->userId,
                'duration_seconds' => $saved->durationSeconds->seconds,
                'logged_on' => $saved->loggedOn,
            ], $ctx);
        }

        return new LogTaskTimeEntryOutput(
            timeEntryId: $saved->id,
            taskId: $saved->taskId,
            userId: $saved->userId,
            durationSeconds: $saved->durationSeconds->seconds,
            loggedOnDate: $saved->loggedOn,
        );
    }
}
