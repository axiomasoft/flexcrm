<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Tasks\Tests\Unit;

use DateTimeImmutable;
use DateTimeZone;
use FlexChassis\Kernel\Identifiers\UuidV7 as KernelUuidV7;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexCrm\Modules\SavedViews\Domain\Contracts\WakeupDispatcher;
use FlexCrm\Modules\SavedViews\Domain\Contracts\WakeupIntent;
use FlexCrm\Modules\Tasks\Application\Actions\ConfigureTaskRecurrenceAction;
use FlexCrm\Modules\Tasks\Application\Actions\ConfigureTaskRecurrenceInput;
use FlexCrm\Modules\Tasks\Application\Actions\CreateTaskTemplateAction;
use FlexCrm\Modules\Tasks\Application\Actions\InstantiateTaskTemplateAction;
use FlexCrm\Modules\Tasks\Application\Actions\InstantiateTaskTemplateInput;
use FlexCrm\Modules\Tasks\Application\Actions\LogTaskTimeEntryAction;
use FlexCrm\Modules\Tasks\Application\Actions\LogTaskTimeEntryInput;
use FlexCrm\Modules\Tasks\Application\Actions\RoleBindingOverrideInput;
use FlexCrm\Modules\Tasks\Application\Actions\ScheduleWakeupAction;
use FlexCrm\Modules\Tasks\Application\Actions\ScheduleWakeupInput;
use FlexCrm\Modules\Tasks\Application\Actions\SpawnTasksFromEventAction;
use FlexCrm\Modules\Tasks\Application\Actions\SpawnTasksFromEventInput;
use FlexCrm\Modules\Tasks\Application\Actions\SpawnTaskSpecInput;
use FlexCrm\Modules\Tasks\Application\Queries\GetMemberKpiInput;
use FlexCrm\Modules\Tasks\Application\Queries\GetMemberKpiQuery;
use FlexCrm\Modules\Tasks\Application\Services\RecurrenceMaterializerService;
use FlexCrm\Modules\Tasks\Application\Services\WorkdayScheduleMathService;
use FlexCrm\Modules\Tasks\Domain\Contracts\DependencyGraphRepository;
use FlexCrm\Modules\Tasks\Domain\Contracts\KpiCalculator;
use FlexCrm\Modules\Tasks\Domain\Contracts\RecurrenceRepository;
use FlexCrm\Modules\Tasks\Domain\Contracts\TaskRepository;
use FlexCrm\Modules\Tasks\Domain\Contracts\TaskTemplateRepository;
use FlexCrm\Modules\Tasks\Domain\Contracts\TimeEntryRepository;
use FlexCrm\Modules\Tasks\Domain\Contracts\WakeupScheduler;
use FlexCrm\Modules\Tasks\Domain\Entities\Checklist;
use FlexCrm\Modules\Tasks\Domain\Entities\ChecklistItem;
use FlexCrm\Modules\Tasks\Domain\Entities\MemberKpiReport;
use FlexCrm\Modules\Tasks\Domain\Entities\RecurrenceRule;
use FlexCrm\Modules\Tasks\Domain\Entities\Task;
use FlexCrm\Modules\Tasks\Domain\Entities\TaskDependency;
use FlexCrm\Modules\Tasks\Domain\Entities\TaskTemplate;
use FlexCrm\Modules\Tasks\Domain\Entities\TimeEntry;
use FlexCrm\Modules\Tasks\Domain\Enums\TaskStatus;
use FlexCrm\Modules\Tasks\Domain\ValueObjects\DurationSeconds;
use FlexCrm\Modules\Tasks\Infrastructure\Calendar\CalendarModuleWorkReader;
use FlexCrm\Modules\Tasks\Infrastructure\Recurrence\RlanvinRruleEvaluator;
use FlexCrm\Sdk\Operations\OperationContext;
use FlexCrm\Sdk\ValueObjects\UuidV7;
use PHPUnit\Framework\TestCase;

require_once __DIR__.'/bootstrap.php';
require_once dirname(__DIR__, 3).'/SavedViews/src/Domain/Contracts/WakeupIntent.php';
require_once dirname(__DIR__, 3).'/SavedViews/src/Domain/Contracts/WakeupDispatcher.php';

final class TaskRruleAndDurationSecondsTest extends TestCase
{
    private const string ACCOUNT_ID = '0194f3a0-1000-7000-8000-000000000001';
    private const string COMPANY_ID = '0194f3a0-1000-7000-8000-000000000002';
    private const string ACTOR_ID = '0194f3a0-1000-7000-8000-000000000003';
    private const string MEMBER_ID = '0194f3a0-1000-7000-8000-000000000004';
    private const string PROJECT_ID = '0194f3a0-1000-7000-8000-000000000010';
    private const string TASK_ID = '0194f3a0-2000-7000-8000-000000000020';
    private const string TEMPLATE_ID = '0194f3a0-3000-7000-8000-000000000030';

    public function test_task_duration_defaults_and_explicit_values_survive_updates(): void
    {
        $task = new Task(self::TASK_ID, self::COMPANY_ID, self::ACTOR_ID, 'Default durations');
        self::assertSame(0, $task->estimatedSeconds->seconds);
        self::assertSame(0, $task->loggedSeconds->seconds);

        $withTime = new Task(
            self::TASK_ID, self::COMPANY_ID, self::ACTOR_ID, 'Recorded durations',
            estimatedSeconds: DurationSeconds::fromInt(120),
            loggedSeconds: DurationSeconds::fromInt(45),
        );
        $updated = $withTime->withUpdates(title: 'Retitled')->withStatus(TaskStatus::InProgress);
        self::assertSame(120, $updated->estimatedSeconds->seconds);
        self::assertSame(45, $updated->loggedSeconds->seconds);
    }

    public function test_rrule_with_creator_timezone_asia_vladivostok_schedules_exact_utc_wakeup(): void
    {
        $timeline = [];
        $task = new Task(self::TASK_ID, self::COMPANY_ID, self::ACTOR_ID, 'Weekly sync', TaskStatus::Open, 2, self::PROJECT_ID);
        $tasks = $this->createTaskRepo([self::TASK_ID => $task]);
        $recurrenceRepo = new class($timeline) implements RecurrenceRepository {
            public ?RecurrenceRule $saved = null;
            /** @param list<string> $timeline */
            public function __construct(private array &$timeline) {}
            public function findById(string $companyId, string $ruleId): ?RecurrenceRule { return $this->saved; }
            public function findByTaskId(string $companyId, string $taskId): ?RecurrenceRule { return $this->saved; }
            public function upsertRule(RecurrenceRule $rule): RecurrenceRule
            {
                $this->timeline[] = 'upsertRule';

                return $this->saved = $rule;
            }
        };

        $recordedWakeups = [];
        $scheduler = new class($recordedWakeups, $timeline) implements WakeupScheduler {
            /**
             * @param list<array{wakeupType: string, dueAtUtc: DateTimeImmutable, payload: array<mixed>, context: ?OperationContext}> $recorded
             * @param list<string> $timeline
             */
            public function __construct(private array &$recorded, private array &$timeline) {}
            public function schedule(string $companyId, string $entityType, string $entityId, string $wakeupType, string $dedupeKey, DateTimeImmutable $dueAtUtc, array $payload = [], ?string $correlationId = null, ?OperationContext $context = null): string
            {
                $this->timeline[] = 'schedule';
                $this->recorded[] = ['wakeupType' => $wakeupType, 'dueAtUtc' => $dueAtUtc, 'payload' => $payload, 'context' => $context];

                return '0194f3a0-9999-7000-8000-000000000001';
            }
            public function cancel(string $companyId, string $wakeupType, string $dedupeKey, ?OperationContext $context = null): ?string { return null; }
        };

        $evaluator = new RlanvinRruleEvaluator();
        $materializer = new RecurrenceMaterializerService(
            wakeupScheduler: $scheduler,
            rruleValidator: static fn (string $rrule, string $tz): mixed => $evaluator->assertValidRrule($rrule, $tz),
            nextOccurrenceResolver: static fn (
                string $rrule,
                string $tz,
                string $anchorDate,
                string $wallTime,
                DateTimeImmutable $notBeforeUtc,
                ?string $untilDate,
            ): ?DateTimeImmutable => $evaluator->nextOccurrenceUtc($rrule, $tz, $anchorDate, $wallTime, $notBeforeUtc, $untilDate),
        );
        $action = new ConfigureTaskRecurrenceAction($tasks, $recurrenceRepo, $materializer);
        $ctx = $this->makeContext();

        // 2026-12-07 is Monday; 09:00:00 Asia/Vladivostok (UTC+10) == 2026-12-06T23:00:00Z.
        // Calling at 2026-12-07T00:00:00Z (Monday 10:00 local) skips Monday 09:00 and picks Wednesday 2026-12-09 09:00+10:00 == 2026-12-08T23:00:00Z!
        $out = $action->execute(new ConfigureTaskRecurrenceInput(
            taskId: self::TASK_ID,
            rrule: 'FREQ=WEEKLY;BYDAY=MO,WE',
            creatorTimezone: 'Asia/Vladivostok',
            anchorLocalDate: '2026-12-07',
            wallTime: '09:00:00',
            nowUtcIso8601: '2026-12-07T00:00:00+00:00',
        ), $ctx);

        self::assertSame(['upsertRule', 'schedule'], $timeline, 'S05: recurrence intent must be persisted before scheduling wakeup.');
        self::assertSame('Asia/Vladivostok', $out->creatorTimezone);
        self::assertSame('2026-12-08T23:00:00Z', $out->nextOccurrenceUtcIso8601);
        self::assertCount(1, $recordedWakeups);
        self::assertSame('2026-12-08T23:00:00+00:00', $recordedWakeups[0]['dueAtUtc']->format(DateTimeImmutable::ATOM));
        self::assertSame('tasks.recurrence_materialize', $recordedWakeups[0]['wakeupType']);
        self::assertSame($ctx, $recordedWakeups[0]['context']);

        // Also test ScheduleWakeupAction (Wire-only)
        $wireAction = new ScheduleWakeupAction($scheduler);
        $wireCtx = $this->makeContext(channel: 'wire', callerCell: 'crm');
        $wireOut = $wireAction->execute(new ScheduleWakeupInput(
            wakeupType: 'tasks.due_reminder',
            dedupeKey: 'due:'.self::TASK_ID,
            entityType: 'tasks.task',
            entityId: self::TASK_ID,
            dueAtIso8601: '2026-12-08T23:00:00Z',
        ), $wireCtx);
        self::assertSame('schedule', $wireOut->action);
        self::assertCount(2, $recordedWakeups);
        self::assertSame($wireCtx, $recordedWakeups[1]['context']);
    }

    public function test_template_instantiation_and_idempotent_event_spawn(): void
    {
        $calendar = new CalendarModuleWorkReader(
            exceptionMinutesResolver: static fn (string $companyId, string $ymd): ?int => $ymd === '2026-05-01' ? 0 : null,
        );
        $math = new WorkdayScheduleMathService($calendar);
        $tasks = $this->createTaskRepo([]);
        $depRepo = new class implements DependencyGraphRepository {
            /** @var list<TaskDependency> */
            public array $edges = [];
            public function listByTask(string $companyId, string $taskId): array { return $this->edges; }
            public function listByCompany(string $companyId): array { return $this->edges; }
            public function wouldCreateCycle(string $companyId, string $predecessorTaskId, string $successorTaskId): bool { return false; }
            public function upsertDependency(TaskDependency $dependency): TaskDependency { $this->edges[] = $dependency; return $dependency; }
        };

        $template = new TaskTemplate(
            id: self::TEMPLATE_ID,
            companyId: self::COMPANY_ID,
            title: 'Deal Onboarding',
            authorUserId: self::ACTOR_ID,
            nodes: [
                ['node_key' => 'kickoff', 'title' => 'Kickoff', 'parent_node_key' => 'setup', 'role_slot' => 'pm', 'relative_offset_workdays' => 1, 'estimated_seconds' => 1800],
                ['node_key' => 'setup', 'title' => 'Setup', 'role_slot' => 'eng', 'relative_offset_workdays' => 2, 'estimated_seconds' => 3600],
            ],
            roleBindings: ['pm' => self::ACTOR_ID],
            dagEdges: [['from' => 'kickoff', 'to' => 'setup', 'dependency_type' => 'FS', 'lag_work_minutes' => 0]],
            recurrenceRrule: 'FREQ=MONTHLY;BYMONTHDAY=1',
        );
        $templateRepo = new class($template) implements TaskTemplateRepository {
            public function __construct(private TaskTemplate $tpl) {}
            public function findById(string $companyId, string $templateId): ?TaskTemplate { return $this->tpl->id === $templateId ? $this->tpl : null; }
            public function save(TaskTemplate $template): TaskTemplate { return $this->tpl = $template; }
        };

        class_exists(CreateTaskTemplateAction::class);
        $instantiate = new InstantiateTaskTemplateAction($templateRepo, $tasks, $depRepo, $math);
        $ctx = $this->makeContext();

        // Anchor 2026-04-30 (Thu); 05-01 is holiday, 05-02/03 weekend -> +1 workday = 2026-05-04, +2 workdays = 2026-05-05
        $instOut = $instantiate->execute(new InstantiateTaskTemplateInput(
            templateId: self::TEMPLATE_ID,
            anchorAtIso8601: '2026-04-30T10:00:00+00:00',
            projectId: self::PROJECT_ID,
            roleBindings: [new RoleBindingOverrideInput('eng', self::MEMBER_ID)],
        ), $ctx);

        self::assertCount(2, $instOut->tasks);
        self::assertSame(1, $instOut->linkedDependenciesCount);
        self::assertSame('FREQ=MONTHLY;BYMONTHDAY=1', $instOut->recurrenceRrule);
        self::assertSame(self::ACTOR_ID, $instOut->tasks[0]->assigneeUserId);
        self::assertSame('2026-05-04T10:00:00+00:00', $instOut->tasks[0]->dueAtIso8601);
        self::assertSame(self::MEMBER_ID, $instOut->tasks[1]->assigneeUserId);
        self::assertSame('2026-05-05T10:00:00+00:00', $instOut->tasks[1]->dueAtIso8601);
        self::assertSame(['kickoff', 'setup'], array_column($instOut->tasks, 'nodeKey'));
        $child = $tasks->findById(self::COMPANY_ID, $instOut->tasks[0]->taskId);
        self::assertSame($instOut->tasks[1]->taskId, $child?->parentTaskId);
        self::assertSame($instOut->tasks[1]->taskId, $depRepo->edges[0]->successorTaskId);

        // Idempotent event spawn for sales.deal.won.v1
        $spawner = new SpawnTasksFromEventAction($tasks, $math);
        $eventId = '0194f3a0-5555-7000-8000-000000000055';
        $spawnIn = new SpawnTasksFromEventInput(
            eventId: $eventId,
            eventType: 'sales.deal.won.v1',
            anchorAtIso8601: '2026-04-30T10:00:00+00:00',
            projectId: self::PROJECT_ID,
            tasks: [new SpawnTaskSpecInput('Prepare contract', self::MEMBER_ID, 1, 7200)],
        );
        $first = $spawner->execute($spawnIn, $ctx);
        $second = $spawner->execute($spawnIn, $ctx);

        self::assertCount(1, $first->spawnedTaskIds);
        self::assertSame($first->spawnedTaskIds, $second->spawnedTaskIds);
    }

    public function test_minute_offset_template_fails_before_creating_tasks_through_workday_operation(): void
    {
        $template = new TaskTemplate(self::TEMPLATE_ID, self::COMPANY_ID, 'Legacy template', self::ACTOR_ID, [
            ['node_key' => 'root', 'title' => 'Build', 'relative_start_offset_min' => -25,
                'relative_due_offset_min' => 80, 'calendar_mode' => 'calendar'],
        ], usesMinuteOffsets: true);
        $templates = $this->createStub(TaskTemplateRepository::class);
        $templates->method('findById')->willReturn($template);
        $tasks = $this->createMock(TaskRepository::class);
        $tasks->expects(self::never())->method('create');
        $dependencies = $this->createMock(DependencyGraphRepository::class);
        $dependencies->expects(self::never())->method('upsertDependency');
        $action = new InstantiateTaskTemplateAction(
            $templates, $tasks, $dependencies, new WorkdayScheduleMathService(new CalendarModuleWorkReader()),
        );

        try {
            $result = $action->execute(new InstantiateTaskTemplateInput(self::TEMPLATE_ID, '2026-04-30'), $this->makeContext());
            self::fail('Created '.count($result->tasks).' tasks from a minute-offset template through the workday operation.');
        } catch (DomainProblem $problem) {
            self::assertSame(422, $problem->httpStatus());
            self::assertSame('tasks.template_incompatible_format', $problem->errorCode);
        }
    }

    public function test_invalid_template_parent_graph_fails_before_creating_any_tasks(): void
    {
        foreach (['missing', 'child'] as $parentOfBranch) {
            $template = new TaskTemplate(self::TEMPLATE_ID, self::COMPANY_ID, 'Invalid hierarchy', self::ACTOR_ID, [
                ['node_key' => 'root', 'title' => 'Valid root'],
                ['node_key' => 'branch', 'title' => 'Branch', 'parent_node_key' => $parentOfBranch],
                ['node_key' => 'child', 'title' => 'Child', 'parent_node_key' => 'branch'],
            ]);
            $templates = $this->createStub(TaskTemplateRepository::class);
            $templates->method('findById')->willReturn($template);
            $tasks = $this->createTaskRepo([]);
            $action = new InstantiateTaskTemplateAction(
                $templates,
                $tasks,
                $this->createStub(DependencyGraphRepository::class),
                new WorkdayScheduleMathService(new CalendarModuleWorkReader()),
            );

            try {
                $result = $action->execute(new InstantiateTaskTemplateInput(self::TEMPLATE_ID, '2026-04-30'), $this->makeContext());
                self::fail('Created '.count($result->tasks).' tasks from an invalid hierarchy.');
            } catch (DomainProblem $problem) {
                self::assertSame(422, $problem->httpStatus());
                self::assertSame('tasks.invalid_template', $problem->errorCode);
            }
            self::assertSame([], $tasks->search(self::COMPANY_ID, []));
        }
    }

    public function test_duration_seconds_integer_only_kpi_and_dod_incomplete_422(): void
    {
        $task = new Task(
            id: self::TASK_ID,
            companyId: self::COMPANY_ID,
            creatorUserId: self::ACTOR_ID,
            title: 'Code review',
            status: TaskStatus::InProgress,
            priority: 2,
            estimatedSeconds: DurationSeconds::fromInt(3600),
            version: 1,
        );
        $tasks = $this->createTaskRepo([self::TASK_ID => $task]);

        $entriesRepo = new class implements TimeEntryRepository {
            /** @var list<TimeEntry> */
            public array $entries = [];
            public function recordEntry(TimeEntry $entry): TimeEntry { $this->entries[] = $entry; return $entry; }
            public function listByTask(string $companyId, string $taskId): array { return $this->entries; }
        };

        $logAction = new LogTaskTimeEntryAction($tasks, $entriesRepo);
        $ctx = $this->makeContext();

        $logged = $logAction->execute(new LogTaskTimeEntryInput(self::TASK_ID, 1800, '2026-12-04'), $ctx);
        self::assertSame(1800, $logged->durationSeconds);

        // KPI operates strictly in integer seconds
        $kpiCalc = new class implements KpiCalculator {
            public function computeForMember(string $companyId, string $memberId, string $fromDate, string $throughDate): MemberKpiReport
            {
                return new MemberKpiReport(
                    $companyId, $memberId, $fromDate, $throughDate,
                    assignedCount: 3, submittedCount: 2, completedCount: 2, onTimeCount: 2, overdueCount: 0, reworkCount: 0,
                    plannedSeconds: DurationSeconds::fromInt(3600),
                    loggedSeconds: DurationSeconds::fromInt(1800),
                );
            }
        };
        $kpiQuery = new GetMemberKpiQuery($kpiCalc);
        $kpiOut = $kpiQuery->execute(new GetMemberKpiInput(self::MEMBER_ID, '2026-12-01', '2026-12-31'), $ctx);
        self::assertSame(3600, $kpiOut->plannedSeconds);
        self::assertSame(1800, $kpiOut->loggedSeconds);

        // Fractional duration_seconds (12.5 / '12.5') => 422 tasks.invalid_duration
        foreach ([12.5, '12.5'] as $fractional) {
            try {
                $ignored = DurationSeconds::fromInput($fractional);
                unset($ignored);
                self::fail('Expected fractional duration_seconds to be rejected.');
            } catch (DomainProblem $problem) {
                self::assertSame(422, $problem->httpStatus());
                self::assertSame('tasks.invalid_duration', $problem->errorCode);
            }
        }
        try {
            $ignored = $logAction->execute(new LogTaskTimeEntryInput(self::TASK_ID, '12.5'), $ctx);
            unset($ignored);
            self::fail('Expected LogTaskTimeEntryAction with 12.5 to fail with 422.');
        } catch (DomainProblem $problem) {
            self::assertSame(422, $problem->httpStatus());
            self::assertSame('tasks.invalid_duration', $problem->errorCode);
        }

        $checklist = new Checklist(self::TASK_ID, self::COMPANY_ID, [
            new ChecklistItem('0194f3a0-0000-7000-8000-000000000001', self::COMPANY_ID, self::TASK_ID,
                'Run tests', isCompleted: false, isMandatory: true),
        ]);
        try {
            $checklist->assertAllMandatoryCompleted();
            self::fail('Expected incomplete DoD checklist to block done transition with 422.');
        } catch (DomainProblem $problem) {
            self::assertSame(422, $problem->httpStatus());
            self::assertSame('tasks.dod_incomplete', $problem->errorCode);
        }
    }

    public function test_wakeup_scheduler_cancel_delegates_or_fails_closed_without_synthesizing(): void
    {
        $ctx = $this->makeContext();

        // 1. Null dispatcher => fail closed tasks.wakeup_dispatcher_unavailable
        $nullScheduler = RlanvinRruleEvaluator::wakeupScheduler(null, static fn (): OperationContext => $ctx);
        try {
            $ignored = $nullScheduler->cancel(self::COMPANY_ID, 'tasks.due_reminder', 'due:1', $ctx);
            unset($ignored);
            self::fail('Expected null dispatcher to fail closed.');
        } catch (DomainProblem $problem) {
            self::assertSame('tasks.wakeup_dispatcher_unavailable', $problem->errorCode);
        }

        // 2. Dispatcher without cancel() => fail closed tasks.wakeup_cancel_unsupported (0 dispatched .cancelled wakeups)
        $dispatched = [];
        $dispatchOnly = new class($dispatched) implements WakeupDispatcher {
            /** @param list<WakeupIntent> $dispatched */
            public function __construct(private array &$dispatched) {}
            public function dispatch(WakeupIntent $intent, OperationContext $ctx): string { $this->dispatched[] = $intent; return '0194f3a0-9999-7000-8000-000000000001'; }
            public function dispatchBatch(array $intents, OperationContext $ctx): array { return []; }
            public function dispatchFromCursor(string $streamKey, ?string $cursor, int $batchSize, OperationContext $ctx): array { return ['dispatched' => 0, 'next_cursor' => null]; }
        };
        $unsupportedScheduler = RlanvinRruleEvaluator::wakeupScheduler($dispatchOnly, static fn (): OperationContext => $ctx);
        try {
            $ignored = $unsupportedScheduler->cancel(self::COMPANY_ID, 'tasks.due_reminder', 'due:1', $ctx);
            unset($ignored);
            self::fail('Expected unsupported cancel() to fail closed.');
        } catch (DomainProblem $problem) {
            self::assertSame('tasks.wakeup_cancel_unsupported', $problem->errorCode);
        }
        self::assertSame([], $dispatched, 'cancel() must never dispatch a synthetic .cancelled wakeup.');

        // 3. Dispatcher exposing cancel() => delegates directly
        $cancelledCalls = [];
        $cancellable = new class($cancelledCalls) implements WakeupDispatcher {
            /** @param list<array{companyId: string, wakeupType: string, dedupeKey: string}> $calls */
            public function __construct(private array &$calls) {}
            public function dispatch(WakeupIntent $intent, OperationContext $ctx): string { return '0194f3a0-9999-7000-8000-000000000002'; }
            public function dispatchBatch(array $intents, OperationContext $ctx): array { return []; }
            public function dispatchFromCursor(string $streamKey, ?string $cursor, int $batchSize, OperationContext $ctx): array { return ['dispatched' => 0, 'next_cursor' => null]; }
            public function cancel(string $companyId, string $wakeupType, string $dedupeKey, ?OperationContext $context = null): ?string
            {
                $this->calls[] = ['companyId' => $companyId, 'wakeupType' => $wakeupType, 'dedupeKey' => $dedupeKey];

                return '0194f3a0-9999-7000-8000-000000000009';
            }
        };
        $delegatingScheduler = RlanvinRruleEvaluator::wakeupScheduler($cancellable, static fn (): OperationContext => $ctx);
        $cancelledId = $delegatingScheduler->cancel(self::COMPANY_ID, 'tasks.due_reminder', 'due:1', $ctx);
        self::assertSame('0194f3a0-9999-7000-8000-000000000009', $cancelledId);
        self::assertSame([['companyId' => self::COMPANY_ID, 'wakeupType' => 'tasks.due_reminder', 'dedupeKey' => 'due:1']], $cancelledCalls);
    }

    /**
     * @param array<string, Task> $initial
     */
    private function createTaskRepo(array $initial): TaskRepository
    {
        return new class($initial) implements TaskRepository {
            /** @var array<string, list<string>> */
            private array $receipts = [];
            /** @param array<string, Task> $store */
            public function __construct(private array $store) {}

            public function findById(string $companyId, string $taskId, bool $forUpdate = false): ?Task
            {
                $task = $this->store[strtolower($taskId)] ?? null;

                return $task !== null && $task->companyId === $companyId ? $task : null;
            }
            public function search(string $companyId, array $filters, int $limit = 50, ?string $afterId = null): array { return array_values($this->store); }
            public function create(Task $task): Task { $this->store[strtolower($task->id)] = $task; return $task; }
            public function updateWithOcc(Task $task, int $expectedVersion): Task { $this->store[strtolower($task->id)] = $task; return $task; }
            public function softDelete(string $companyId, string $taskId, int $expectedVersion): int { return $expectedVersion + 1; }
            public function findBoardPositions(string $companyId, string $taskId): array { return []; }
            public function spawnFromEventIdempotent(string $companyId, string $eventId, array $tasksToCreate): array
            {
                $key = $companyId.':'.strtolower($eventId);
                if (isset($this->receipts[$key])) {
                    return $this->receipts[$key];
                }
                $ids = [];
                foreach ($tasksToCreate as $task) {
                    $this->store[strtolower($task->id)] = $task;
                    $ids[] = $task->id;
                }

                return $this->receipts[$key] = $ids;
            }
        };
    }

    private function makeContext(string $channel = 'in_process', ?string $callerCell = null): OperationContext
    {
        return new OperationContext(
            accountId: UuidV7::fromString(self::ACCOUNT_ID),
            activeCompanyId: UuidV7::fromString(self::COMPANY_ID),
            companyMode: 'company',
            visibleCompanyIds: [self::COMPANY_ID],
            actorUserId: UuidV7::fromString(self::ACTOR_ID),
            activeRoleId: null,
            orgScopeLtree: 'root',
            licensedAppSlots: ['plan:base'],
            policyEpoch: 1,
            operationId: UuidV7::fromString(KernelUuidV7::generate()),
            idempotencyKey: null,
            traceparent: '00-aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa-bbbbbbbbbbbbbbbb-01',
            deadlineMonotonicNs: (int) hrtime(true) + 5_000_000_000,
            channel: $channel,
            callerCell: $callerCell,
        );
    }
}
