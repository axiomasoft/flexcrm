<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Tasks\Tests\Unit;

use DateTimeImmutable;
use DateTimeZone;
use FlexChassis\Kernel\Identifiers\UuidV7 as KernelUuidV7;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexCrm\Modules\Tasks\Application\Actions\CreateTaskTemplateAction;
use FlexCrm\Modules\Tasks\Application\Actions\CreateTaskTemplateInput;
use FlexCrm\Modules\Tasks\Application\Actions\LinkTaskDependencyAction;
use FlexCrm\Modules\Tasks\Application\Actions\LinkTaskDependencyInput;
use FlexCrm\Modules\Tasks\Application\Actions\TemplateDagEdgeSpecInput;
use FlexCrm\Modules\Tasks\Application\Actions\TemplateNodeSpecInput;
use FlexCrm\Modules\Tasks\Application\Queries\GetTaskDependencyGraphInput;
use FlexCrm\Modules\Tasks\Application\Queries\GetTaskDependencyGraphQuery;
use FlexCrm\Modules\Tasks\Application\Services\TaskDagCycleGuardService;
use FlexCrm\Modules\Tasks\Domain\Dependency\DependencyCycle;
use FlexCrm\Modules\Tasks\Application\Services\WorkdayScheduleMathService;
use FlexCrm\Modules\Tasks\Domain\Contracts\DependencyGraphRepository;
use FlexCrm\Modules\Tasks\Domain\Contracts\TaskRepository;
use FlexCrm\Modules\Tasks\Domain\Contracts\TaskTemplateRepository;
use FlexCrm\Modules\Tasks\Domain\Contracts\WorkCalendarReader;
use FlexCrm\Modules\Tasks\Domain\Entities\Task;
use FlexCrm\Modules\Tasks\Domain\Entities\TaskDependency;
use FlexCrm\Modules\Tasks\Domain\Enums\DependencyType;
use FlexCrm\Modules\Tasks\Domain\Enums\TaskStatus;
use FlexCrm\Modules\Tasks\Domain\ValueObjects\LagWorkMinutes;
use FlexCrm\Modules\Tasks\Infrastructure\Calendar\CalendarModuleWorkReader;
use FlexCrm\Sdk\Operations\OperationContext;
use FlexCrm\Sdk\ValueObjects\UuidV7;
use PHPUnit\Framework\TestCase;

require_once __DIR__.'/bootstrap.php';

final class TaskDagCycleAndWorkdayMathTest extends TestCase
{
    private const string ACCOUNT_ID = '0194f3a0-1000-7000-8000-000000000001';
    private const string COMPANY_ID = '0194f3a0-1000-7000-8000-000000000002';
    private const string ACTOR_ID = '0194f3a0-1000-7000-8000-000000000003';
    private const string PROJECT_ID = '0194f3a0-1000-7000-8000-000000000010';
    private const string TASK_A = '0194f3a0-2000-7000-8000-00000000000a';
    private const string TASK_B = '0194f3a0-2000-7000-8000-00000000000b';
    private const string TASK_C = '0194f3a0-2000-7000-8000-00000000000c';
    private const string TASK_D = '0194f3a0-2000-7000-8000-00000000000d';

    public function test_links_fs_ss_ff_sf_and_computes_lag_480_across_weekend_and_preholiday(): void
    {
        // 2026-04-30 (Thu) = shortened pre-holiday (-1h => 420 min), 2026-05-01 (Fri) = holiday (0 min),
        // 2026-05-02/03 (Sat/Sun) = weekend (0 min), 2026-05-04 (Mon) = normal workday (480 min)
        $calendar = new CalendarModuleWorkReader(
            exceptionMinutesResolver: static function (string $companyId, string $ymd): ?int {
                return match ($ymd) {
                    '2026-04-30' => 420,
                    '2026-05-01' => 0,
                    default => null,
                };
            },
        );
        $math = new WorkdayScheduleMathService($calendar);

        $taskStore = $this->seedTaskStore([
            self::TASK_A => new Task(self::TASK_A, self::COMPANY_ID, self::ACTOR_ID, 'Task A', TaskStatus::Open, 2, self::PROJECT_ID),
            self::TASK_B => new Task(self::TASK_B, self::COMPANY_ID, self::ACTOR_ID, 'Task B', TaskStatus::Open, 2, self::PROJECT_ID),
            self::TASK_C => new Task(self::TASK_C, self::COMPANY_ID, self::ACTOR_ID, 'Task C', TaskStatus::Open, 2, self::PROJECT_ID),
            self::TASK_D => new Task(self::TASK_D, self::COMPANY_ID, self::ACTOR_ID, 'Task D', TaskStatus::Open, 2, self::PROJECT_ID),
        ]);
        $depRepo = $this->createInMemoryDependencyRepo();
        $guard = new TaskDagCycleGuardService($depRepo);
        $linkAction = new LinkTaskDependencyAction($taskStore, $depRepo, $guard, $math);
        $graphQuery = new GetTaskDependencyGraphQuery($depRepo);
        $ctx = $this->makeContext();

        // FS with lag_work_minutes = 480 starting 2026-04-30T09:00:00Z:
        // Thu 04-30 consumes 420m (-1h preholiday), Fri 05-01 holiday skipped, Sat/Sun skipped, Mon 05-04 consumes remaining 60m -> 10:00:00Z
        $fsOut = $linkAction->execute(new LinkTaskDependencyInput(
            taskId: self::TASK_A,
            successorTaskId: self::TASK_B,
            dependencyType: 'FS',
            lagWorkMinutes: 480,
            predecessorStartIso8601: '2026-04-29T09:00:00+00:00',
            predecessorFinishIso8601: '2026-04-30T09:00:00+00:00',
        ), $ctx);

        self::assertSame('FS', $fsOut->dependencyType);
        self::assertSame(480, $fsOut->lagWorkMinutes);
        self::assertSame('start', $fsOut->constrainedBoundary);
        self::assertSame('2026-05-04T10:00:00+00:00', $fsOut->earliestSuccessorIso8601);

        // SS, FF, SF edges
        $ssOut = $linkAction->execute(new LinkTaskDependencyInput(
            taskId: self::TASK_B,
            successorTaskId: self::TASK_C,
            dependencyType: 'SS',
            lagWorkMinutes: 120,
            predecessorStartIso8601: '2026-05-04T10:00:00+00:00',
            predecessorFinishIso8601: '2026-05-04T16:00:00+00:00',
        ), $ctx);
        self::assertSame('SS', $ssOut->dependencyType);
        self::assertSame('start', $ssOut->constrainedBoundary);
        self::assertSame('2026-05-04T12:00:00+00:00', $ssOut->earliestSuccessorIso8601);

        $ffOut = $linkAction->execute(new LinkTaskDependencyInput(
            taskId: self::TASK_B,
            successorTaskId: self::TASK_D,
            dependencyType: 'FF',
            lagWorkMinutes: 0,
            predecessorStartIso8601: '2026-05-04T10:00:00+00:00',
            predecessorFinishIso8601: '2026-05-04T16:00:00+00:00',
        ), $ctx);
        self::assertSame('FF', $ffOut->dependencyType);
        self::assertSame('finish', $ffOut->constrainedBoundary);
        self::assertSame('2026-05-04T16:00:00+00:00', $ffOut->earliestSuccessorIso8601);

        $sfOut = $linkAction->execute(new LinkTaskDependencyInput(
            taskId: self::TASK_C,
            successorTaskId: self::TASK_D,
            dependencyType: 'SF',
            lagWorkMinutes: -60,
            predecessorStartIso8601: '2026-05-04T12:00:00+00:00',
            predecessorFinishIso8601: '2026-05-04T17:00:00+00:00',
        ), $ctx);
        self::assertSame('SF', $sfOut->dependencyType);
        self::assertSame('finish', $sfOut->constrainedBoundary);
        self::assertSame('2026-05-04T11:00:00+00:00', $sfOut->earliestSuccessorIso8601);

        $graph = $graphQuery->execute(new GetTaskDependencyGraphInput(self::TASK_B), $ctx);
        self::assertCount(3, $graph->edges);
    }

    public function test_calendar_work_reader_invokes_execute_range_query_with_context(): void
    {
        $ctx = $this->makeContext();
        $calls = [];
        $rangeQuery = new class($calls) {
            /** @param list<array{from: string, to: string, company: ?string}> $calls */
            public function __construct(private array &$calls) {}

            public function execute(mixed $in, OperationContext $ctx): object
            {
                $from = is_object($in) ? (string) ($in->fromDate ?? '') : (string) ($in['fromDate'] ?? '');
                $to = is_object($in) ? (string) ($in->toDate ?? '') : (string) ($in['toDate'] ?? '');
                $this->calls[] = ['from' => $from, 'to' => $to, 'company' => $ctx->activeCompanyId?->value];

                $minutes = match ($from) {
                    '2026-04-30' => 420,
                    '2026-05-01' => 0,
                    default => 480,
                };

                return (object) [
                    'calendarCode' => 'RU_FEDERAL',
                    'totalWorkMinutes' => $minutes,
                    'days' => [
                        (object) ['dateYmd' => $from, 'workMinutes' => $minutes],
                    ],
                ];
            }
        };

        $reader = new CalendarModuleWorkReader(
            calendarRangeQuery: $rangeQuery,
            contextResolver: static fn (): OperationContext => $ctx,
        );

        self::assertSame(420, $reader->workMinutesOnDate(self::COMPANY_ID, new DateTimeImmutable('2026-04-30T09:00:00Z')));
        self::assertSame(0, $reader->workMinutesOnDate(self::COMPANY_ID, new DateTimeImmutable('2026-05-01T09:00:00Z')));
        self::assertFalse($reader->isWorkingDay(self::COMPANY_ID, new DateTimeImmutable('2026-05-01T09:00:00Z')));
        self::assertCount(3, $calls);
        self::assertSame(self::COMPANY_ID, $calls[0]['company']);
        $from = new DateTimeImmutable('2026-04-30');
        self::assertSame(['2026-04-30' => 420], $reader->workMinutesInRange(self::COMPANY_ID, $from, $from->modify('+1 day')));
        self::assertSame('2026-05-01', $calls[3]['to']);
    }

    public function test_long_workday_offsets_use_bounded_calendar_ranges_and_keep_local_time(): void
    {
        $calls = 0;
        $largestRange = 0;
        $reader = new CalendarModuleWorkReader(calendarRangeQuery: static function (
            string $company, DateTimeImmutable $from, DateTimeImmutable $through,
        ) use (&$calls, &$largestRange): array {
            ++$calls;
            $minutes = [];
            for ($day = $from; $day <= $through; $day = $day->modify('+1 day')) {
                $ymd = $day->format('Y-m-d');
                $minutes[$ymd] = in_array($ymd, ['2026-03-27', '2026-03-28'], true) ? 0 : 480;
            }
            $largestRange = max($largestRange, count($minutes));

            return $minutes;
        });
        $math = new WorkdayScheduleMathService($reader, $reader->workMinutesInRange(...));
        $anchor = new DateTimeImmutable('2026-03-27 10:30:45', new DateTimeZone('Europe/Berlin'));
        self::assertEquals($anchor->modify('+2 days'), $math->addWorkDays(self::COMPANY_ID, $anchor, 0));
        $afterHolidays = $anchor->modify('+2 days');
        self::assertEquals($afterHolidays->modify('+90 days'), $math->addWorkDays(self::COMPANY_ID, $afterHolidays, 90));

        $calls = 0;
        self::assertEquals($anchor->modify('+4001 days'), $math->addWorkDays(self::COMPANY_ID, $anchor, 4000));
        self::assertLessThan(50, $calls);
        self::assertLessThanOrEqual(90, $largestRange);
    }

    public function test_workday_lookup_uses_the_daily_reader_for_missing_dates_and_stops_on_a_closed_calendar(): void
    {
        $calls = 0;
        $reader = new CalendarModuleWorkReader(exceptionMinutesResolver: static function (string $company, string $day) use (&$calls): int {
            ++$calls;

            return $day === '2026-02-02' ? 480 : 0;
        });
        $math = new WorkdayScheduleMathService($reader, static fn (): array => []);
        $anchor = new DateTimeImmutable('2026-02-01');
        self::assertEquals($anchor->modify('+1 day'), $math->addWorkDays(self::COMPANY_ID, $anchor, 0));
        self::assertSame(2, $calls);

        try {
            $date = $math->addWorkDays(self::COMPANY_ID, $anchor, 0, hrtime(true) - 1);
            self::fail('Scheduled a task after its deadline at '.$date->format('c'));
        } catch (DomainProblem $problem) {
            self::assertSame('protocol.deadline_exceeded', $problem->errorCode);
            self::assertSame(2, $calls);
        }

        foreach ([0, 1] as $offset) {
            try {
                $date = $math->addWorkDays(self::COMPANY_ID, $anchor->modify('+2 days'), $offset);
                self::fail('Scheduled a task on a closed calendar at '.$date->format('c'));
            } catch (DomainProblem $problem) {
                self::assertSame('tasks.calendar_horizon_exceeded', $problem->errorCode);
            }
        }
    }

    public function test_rejects_cycle_a_b_c_a_and_self_link_a_a_with_422(): void
    {
        $taskStore = $this->seedTaskStore([
            self::TASK_A => new Task(self::TASK_A, self::COMPANY_ID, self::ACTOR_ID, 'Task A', TaskStatus::Open, 2, self::PROJECT_ID),
            self::TASK_B => new Task(self::TASK_B, self::COMPANY_ID, self::ACTOR_ID, 'Task B', TaskStatus::Open, 2, self::PROJECT_ID),
            self::TASK_C => new Task(self::TASK_C, self::COMPANY_ID, self::ACTOR_ID, 'Task C', TaskStatus::Open, 2, self::PROJECT_ID),
        ]);
        $depRepo = $this->createInMemoryDependencyRepo();
        $guard = new TaskDagCycleGuardService($depRepo);
        $linkAction = new LinkTaskDependencyAction($taskStore, $depRepo, $guard);
        $ctx = $this->makeContext();

        // A -> B -> C
        $ignored1 = $linkAction->execute(new LinkTaskDependencyInput(self::TASK_A, self::TASK_B, 'FS', 0), $ctx);
        $ignored2 = $linkAction->execute(new LinkTaskDependencyInput(self::TASK_B, self::TASK_C, 'FS', 0), $ctx);
        unset($ignored1, $ignored2);

        // Self-link A -> A => 422 tasks.dependency_cycle_detected
        try {
            $ignored = $linkAction->execute(new LinkTaskDependencyInput(self::TASK_A, self::TASK_A, 'FS', 0), $ctx);
            unset($ignored);
            self::fail('Expected self-link cycle to throw 422 tasks.dependency_cycle_detected.');
        } catch (DomainProblem $problem) {
            self::assertSame(422, $problem->httpStatus());
            self::assertSame('tasks.dependency_cycle_detected', $problem->errorCode);
        }

        // Cycle C -> A (closing A -> B -> C -> A) => 422 tasks.dependency_cycle_detected
        try {
            $ignored = $linkAction->execute(new LinkTaskDependencyInput(self::TASK_C, self::TASK_A, 'FS', 0), $ctx);
            unset($ignored);
            self::fail('Expected transitive cycle A -> B -> C -> A to throw 422 tasks.dependency_cycle_detected.');
        } catch (DomainProblem $problem) {
            self::assertSame(422, $problem->httpStatus());
            self::assertSame('tasks.dependency_cycle_detected', $problem->errorCode);
        }
    }

    public function test_cycle_walk_rejects_a_reachable_cycle_and_allows_a_diamond(): void
    {
        $cycle = [
            (object) ['predecessor_task_id' => self::TASK_B, 'successor_task_id' => self::TASK_C],
            (object) ['predecessor_task_id' => self::TASK_C, 'successor_task_id' => self::TASK_B],
        ];
        self::assertTrue(DependencyCycle::wouldClose(self::TASK_A, self::TASK_B, $cycle));
        self::assertFalse(DependencyCycle::wouldClose(self::TASK_B, self::TASK_A, $cycle));

        $guard = new TaskDagCycleGuardService();
        try {
            $guard->assertAcyclic(self::COMPANY_ID, self::TASK_A, self::TASK_B, [
                new TaskDependency('0194f3a0-2000-7000-8000-0000000000e1', self::COMPANY_ID, self::TASK_B, self::TASK_C, DependencyType::FinishToStart, LagWorkMinutes::zero()),
                new TaskDependency('0194f3a0-2000-7000-8000-0000000000e2', self::COMPANY_ID, self::TASK_C, self::TASK_B, DependencyType::FinishToStart, LagWorkMinutes::zero()),
            ]);
            self::fail('Allowed an edge into a cycle already reachable from the successor.');
        } catch (DomainProblem $problem) {
            self::assertSame('tasks.dependency_cycle_detected', $problem->errorCode);
        }

        $diamond = [
            ['a', 'b'],
            ['a', 'c'],
            ['b', 'd'],
            ['c', 'd'],
        ];
        self::assertFalse(DependencyCycle::wouldClose('x', 'a', $diamond));
        self::assertTrue(DependencyCycle::wouldClose('d', 'a', $diamond));

        $wide = [];
        $layers = 12;
        $width = 6;
        for ($layer = 0; $layer < $layers - 1; ++$layer) {
            for ($from = 0; $from < $width; ++$from) {
                for ($to = 0; $to < $width; ++$to) {
                    $wide[] = ["l{$layer}n{$from}", 'l'.($layer + 1)."n{$to}"];
                }
            }
        }
        self::assertFalse(DependencyCycle::wouldClose('outside', 'l0n0', $wide));
        self::assertTrue(DependencyCycle::wouldClose('l'.($layers - 1).'n0', 'l0n0', $wide));
    }

    public function test_tasks_source_has_zero_attendance_imports(): void
    {
        $srcRoot = dirname(__DIR__, 2).'/src';
        $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($srcRoot));
        foreach ($iterator as $file) {
            if (! $file instanceof \SplFileInfo || ! $file->isFile() || $file->getExtension() !== 'php') {
                continue;
            }
            $contents = (string) file_get_contents($file->getPathname());
            self::assertStringNotContainsString(
                'FlexCrm\\Modules\\Attendance\\',
                $contents,
                'Forbidden Attendance import in '.$file->getPathname(),
            );
        }
    }

    public function test_creating_a_template_validates_all_dependency_components_before_save(): void
    {
        $templates = $this->createMock(TaskTemplateRepository::class);
        $templates->expects(self::once())->method('save')->willReturnArgument(0);
        $action = new CreateTaskTemplateAction($templates);
        $nodes = array_map(
            static fn (string $key): TemplateNodeSpecInput => new TemplateNodeSpecInput($key, $key),
            ['root', 'left', 'right', 'done', '7', '8'],
        );
        $edges = [
            new TemplateDagEdgeSpecInput('left', 'done'),
            new TemplateDagEdgeSpecInput('right', 'done'),
            new TemplateDagEdgeSpecInput('root', 'left'),
            new TemplateDagEdgeSpecInput('root', 'right'),
            new TemplateDagEdgeSpecInput('7', '8'),
        ];
        $result = $action->execute(new CreateTaskTemplateInput('Diamond', $nodes, $edges), $this->makeContext());
        self::assertSame(count($edges), $result->edgeCount);

        foreach ([new TemplateDagEdgeSpecInput('8', '7'), new TemplateDagEdgeSpecInput('done', 'done')] as $cycle) {
            try {
                $saved = $action->execute(new CreateTaskTemplateInput('Cycle', $nodes, [...$edges, $cycle]), $this->makeContext());
                self::fail('Created cyclic template '.$saved->templateId);
            } catch (DomainProblem $problem) {
                self::assertSame(422, $problem->httpStatus());
                self::assertSame('tasks.dependency_cycle_detected', $problem->errorCode);
            }
        }
    }

    /**
     * @param array<string, Task> $initial
     */
    private function seedTaskStore(array $initial): TaskRepository
    {
        return new class($initial) implements TaskRepository {
            /** @param array<string, Task> $store */
            public function __construct(private array $store) {}

            public function findById(string $companyId, string $taskId, bool $forUpdate = false): ?Task
            {
                $task = $this->store[strtolower($taskId)] ?? null;

                return $task !== null && $task->companyId === $companyId ? $task : null;
            }

            public function search(string $companyId, array $filters, int $limit = 50, ?string $afterId = null): array
            {
                return array_values(array_filter(
                    $this->store,
                    static fn (Task $t): bool => $t->companyId === $companyId,
                ));
            }

            public function create(Task $task): Task
            {
                $this->store[strtolower($task->id)] = $task;

                return $task;
            }

            public function updateWithOcc(Task $task, int $expectedVersion): Task
            {
                $this->store[strtolower($task->id)] = $task;

                return $task;
            }

            public function transitionStatus(Task $task, int $expectedVersion): Task
            {
                $this->store[strtolower($task->id)] = $task;

                return $task;
            }

            public function softDelete(string $companyId, string $taskId, int $expectedVersion): int
            {
                return $expectedVersion + 1;
            }

            public function findBoardPositions(string $companyId, string $taskId): array
            {
                return [];
            }

            public function spawnFromEventIdempotent(string $companyId, string $eventId, array $tasksToCreate): array
            {
                return [];
            }
        };
    }

    private function createInMemoryDependencyRepo(): DependencyGraphRepository
    {
        return new class implements DependencyGraphRepository {
            /** @var list<TaskDependency> */
            private array $edges = [];

            public function listByTask(string $companyId, string $taskId): array
            {
                $norm = strtolower($taskId);

                return array_values(array_filter(
                    $this->edges,
                    static fn (TaskDependency $e): bool => $e->companyId === $companyId
                        && (strtolower($e->predecessorTaskId) === $norm || strtolower($e->successorTaskId) === $norm),
                ));
            }

            public function listByCompany(string $companyId): array
            {
                return array_values(array_filter(
                    $this->edges,
                    static fn (TaskDependency $e): bool => $e->companyId === $companyId,
                ));
            }

            public function wouldCreateCycle(string $companyId, string $predecessorTaskId, string $successorTaskId): bool
            {
                $edges = array_values(array_filter(
                    $this->edges,
                    static fn (TaskDependency $edge): bool => $edge->companyId === $companyId,
                ));

                return DependencyCycle::wouldClose($predecessorTaskId, $successorTaskId, $edges);
            }

            public function upsertDependency(TaskDependency $dependency): TaskDependency
            {
                $this->edges[] = $dependency;

                return $dependency;
            }
        };
    }

    private function makeContext(): OperationContext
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
            channel: 'in_process',
        );
    }
}
