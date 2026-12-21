<?php

declare(strict_types=1);

namespace FlexCrm\Tests\CrmCore\Feature\Tasks;

spl_autoload_register(static function (string $class): void {
    $prefix = 'FlexCrm\\Modules\\Tasks\\';
    if (!str_starts_with($class, $prefix)) {
        return;
    }
    $path = dirname(__DIR__, 5).'/modules/crm/Tasks/src/'.str_replace('\\', '/', substr($class, strlen($prefix))).'.php';
    if (is_file($path)) {
        require_once $path;
    }
}, true, true);

use DateTimeImmutable;
use FlexChassis\Kernel\Database\ScopedDatabasePort;
use FlexChassis\Kernel\Identifiers\UuidV7 as OperationId;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Problem\ProblemCategory;
use FlexCrm\Modules\Tasks\Application\Actions\ApplyTaskScheduleAction;
use FlexCrm\Modules\Tasks\Application\Actions\PreviewTaskScheduleAction;
use FlexCrm\Modules\Tasks\Application\Actions\ReadTaskScheduleWindowAction;
use FlexCrm\Modules\Tasks\Application\Dtos\ApplyTaskScheduleInput;
use FlexCrm\Modules\Tasks\Application\Dtos\PreviewTaskScheduleInput;
use FlexCrm\Modules\Tasks\Infrastructure\Persistence\Repositories\PgRecurrenceRepository;
use FlexCrm\Modules\Tasks\Infrastructure\Repositories\PreviewTaskScheduleRepository;
use FlexCrm\Sdk\Operations\OperationContext;
use FlexCrm\Sdk\ValueObjects\UuidV7;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\PostgresConnection;
use PDO;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

#[Group('pg-integration')]
final class PreviewTaskScheduleTest extends TestCase
{
    private string $accountId;
    private string $companyId;
    private string $actorId;
    private string $projectId;
    private PostgresConnection $conn;

    protected function setUp(): void
    {
        parent::setUp();
        $this->accountId = OperationId::generate();
        $this->companyId = OperationId::generate();
        $this->actorId = OperationId::generate();
        $this->projectId = OperationId::generate();
        $this->conn = $this->openConnection();

        $this->inCompany(function (ConnectionInterface $db): void {
            $db->table('tasks.tsk_projects')->insert([
                'id' => $this->projectId,
                'company_id' => $this->companyId,
                'code' => 'GANTT',
                'name' => 'Gantt Schedule Project',
                'owner_id' => $this->actorId,
                'status' => 'active',
            ]);
        });
    }

    protected function tearDown(): void
    {
        try {
            $this->inCompany(function (ConnectionInterface $db): void {
                $db->table('tasks.sys_wakeups')->where('company_id', $this->companyId)->delete();
                $db->table('tasks.tsk_dependencies')->where('company_id', $this->companyId)->delete();
                $db->table('tasks.tsk_tasks')->where('company_id', $this->companyId)->delete();
                $db->table('tasks.tsk_recurrence_rules')->where('company_id', $this->companyId)->delete();
                $db->table('tasks.tsk_projects')->where('company_id', $this->companyId)->delete();
            });
        } finally {
            $this->conn->disconnect();
        }
        parent::tearDown();
    }

    private function openConnection(): PostgresConnection
    {
        $host = getenv('DB_HOST') ?: 'flexcrm-crmfunc-pg19';
        $port = getenv('DB_PORT') ?: '5432';
        $database = getenv('DB_DATABASE') ?: 'template_flexcrm_v1';
        $username = getenv('DB_USERNAME') ?: 'flexcrm';
        $password = getenv('DB_PASSWORD') ?: 'flexcrm';
        $pdo = new PDO(sprintf('pgsql:host=%s;port=%s;dbname=%s', $host, $port, $database), $username, $password, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        ]);

        return new PostgresConnection($pdo, $database, '', ['driver' => 'pgsql']);
    }

    private function db(): PostgresConnection
    {
        return $this->conn;
    }

    public function test_schedule_window_returns_visible_tasks_and_flags_hidden_predecessor(): void
    {
        $hiddenPredId = $this->insertTask('Secret Predecessor', '2026-12-21T06:00:00Z', 3600, '2026-12-25T15:00:00Z');
        $visibleTaskId = $this->insertTask('Visible Task A', '2026-12-21T08:00:00Z', 7200, '2026-12-26T15:00:00Z');
        $visibleSuccId = $this->insertTask('Visible Task B', '2026-12-21T10:00:00Z', 3600, '2026-12-27T15:00:00Z');

        $this->insertDependency($hiddenPredId, $visibleTaskId, 'FS', 0);
        $this->insertDependency($visibleTaskId, $visibleSuccId, 'FS', 30);

        $action = new ReadTaskScheduleWindowAction($this->scopedDb(), $this->scheduleRepo());
        $out = $action->execute(
            [
                'projectId' => $this->projectId,
                'from' => '2026-12-20T00:00:00Z',
                'until' => '2026-12-30T00:00:00Z',
                'limit' => 50,
            ],
            $this->ctx(),
            static fn (array $task): bool => $task['id'] !== $hiddenPredId,
        );

        $items = $out->items['items'];
        $deps = $out->items['dependencies'];

        self::assertCount(2, $items);
        self::assertSame([$visibleTaskId, $visibleSuccId], array_column($items, 'id'));
        self::assertTrue($items[0]['has_hidden_predecessor']);
        self::assertFalse($items[1]['has_hidden_predecessor']);
        // Hidden predecessor edge must not be leaked; only visible->visible edge is returned.
        self::assertCount(1, $deps);
        self::assertSame($visibleTaskId, $deps[0]['predecessor_task_id']);
        self::assertSame($visibleSuccId, $deps[0]['successor_task_id']);
        self::assertSame(30, $deps[0]['lag_minutes']);
    }

    public function test_preview_and_apply_chain_respects_weekend_timezone_preserves_due_at_and_replays_idempotently(): void
    {
        // Friday 2026-12-25 16:00 Europe/Moscow = 2026-12-25T13:00:00Z
        // Task A: 4h (14400s) -> 2h on Friday (16:00-18:00 MSK) + 2h on Monday 2026-12-28 (09:00-11:00 MSK = 08:00Z)
        // Task B (FS, lag 60 min): starts Monday 2026-12-28 12:00 MSK (09:00Z), 2h -> ends Monday 14:00 MSK (11:00Z)
        $dueA = '2026-12-31T18:00:00Z';
        $dueB = '2027-01-05T18:00:00Z';
        $taskA = $this->insertTask('Task A', '2026-12-24T06:00:00Z', 7200, $dueA);
        $taskB = $this->insertTask('Task B', '2026-12-24T09:00:00Z', 7200, $dueB);
        $this->insertDependency($taskA, $taskB, 'FS', 60);

        $previewAction = new PreviewTaskScheduleAction($this->scopedDb(), $this->scheduleRepo());
        $preview = $previewAction->execute(
            new PreviewTaskScheduleInput(
                taskId: $taskA,
                change: ['plannedStartAt' => '2026-12-25T13:00:00Z', 'estimatedSeconds' => 14400],
                zone: 'Europe/Moscow',
            ),
            $this->ctx(),
        )->items;

        self::assertStringStartsWith('pt1.', $preview['planToken']);
        self::assertCount(2, $preview['impacts']);
        self::assertSame($taskA, $preview['impacts'][0]['task_id']);
        self::assertSame('2026-12-25T13:00:00Z', $preview['impacts'][0]['planned_start_at']);
        self::assertSame('2026-12-28T08:00:00Z', $preview['impacts'][0]['planned_end_at']);
        self::assertSame($dueA, $preview['impacts'][0]['due_at']);

        self::assertSame($taskB, $preview['impacts'][1]['task_id']);
        self::assertSame('2026-12-28T09:00:00Z', $preview['impacts'][1]['planned_start_at']);
        self::assertSame('2026-12-28T11:00:00Z', $preview['impacts'][1]['planned_end_at']);
        self::assertSame($dueB, $preview['impacts'][1]['due_at']);

        // Apply with idempotency key K.
        $applyAction = new ApplyTaskScheduleAction($this->scopedDb(), $this->scheduleRepo());
        $idemKey = 'f54-apply-'.OperationId::generate();
        $applied1 = $applyAction->execute(
            new ApplyTaskScheduleInput($taskA, $preview['planToken'], $preview['versions']),
            $this->ctx($idemKey),
        )->items;

        self::assertCount(2, $applied1['updated']);
        self::assertSame(2, $applied1['updated'][0]['version']);
        self::assertSame(2, $applied1['updated'][1]['version']);

        // Exact retry with the same idempotency key K returns the same confirmed result without bumping versions again.
        $applied2 = $applyAction->execute(
            new ApplyTaskScheduleInput($taskA, $preview['planToken'], $preview['versions']),
            $this->ctx($idemKey),
        )->items;

        self::assertEquals($applied1['updated'], $applied2['updated']);

        // Verify due_at remained untouched in PostgreSQL.
        $rowA = $this->fetchTask($taskA);
        $rowB = $this->fetchTask($taskB);
        self::assertSame(2, (int) $rowA->version);
        self::assertSame(2, (int) $rowB->version);
        self::assertSame('2026-12-31T18:00:00Z', (new DateTimeImmutable((string) $rowA->due_at))->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d\TH:i:s\Z'));
        self::assertSame('2027-01-05T18:00:00Z', (new DateTimeImmutable((string) $rowB->due_at))->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d\TH:i:s\Z'));
    }

    public function test_concurrent_version_bump_and_graph_edge_addition_reject_apply_without_partial_writes(): void
    {
        $taskA = $this->insertTask('Chain A', '2026-12-21T06:00:00Z', 3600, '2026-12-30T15:00:00Z');
        $taskB = $this->insertTask('Chain B', '2026-12-21T08:00:00Z', 3600, '2026-12-30T15:00:00Z');
        $taskC = $this->insertTask('Chain C', '2026-12-21T10:00:00Z', 3600, '2026-12-30T15:00:00Z');
        $this->insertDependency($taskA, $taskB, 'FS', 0);

        $previewAction = new PreviewTaskScheduleAction($this->scopedDb(), $this->scheduleRepo());
        $applyAction = new ApplyTaskScheduleAction($this->scopedDb(), $this->scheduleRepo());

        // Case 1: Concurrent version bump on B after preview -> apply must fail with Conflict and NOT change A.
        $preview1 = $previewAction->execute(
            new PreviewTaskScheduleInput($taskA, ['plannedStartAt' => '2026-12-22T06:00:00Z', 'estimatedSeconds' => 7200], zone: 'UTC'),
            $this->ctx(),
        )->items;

        $this->inCompany(function (ConnectionInterface $db) use ($taskB): void {
            $db->table('tasks.tsk_tasks')->where('company_id', $this->companyId)->where('id', $taskB)->increment('version');
        });

        try {
            $_ = $applyAction->execute(
                new ApplyTaskScheduleInput($taskA, $preview1['planToken'], $preview1['versions']),
                $this->ctx('f54-stale-'.OperationId::generate()),
            );
            self::fail('Expected DomainProblem Conflict on stale version of B.');
        } catch (DomainProblem $e) {
            self::assertSame(ProblemCategory::Conflict, $e->category);
            self::assertSame('tasks.stale_version', $e->errorCode);
        }

        // Verify A was NOT modified.
        $rowA = $this->fetchTask($taskA);
        self::assertSame(1, (int) $rowA->version);
        self::assertSame('2026-12-21T06:00:00Z', (new DateTimeImmutable((string) $rowA->planned_start_at))->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d\TH:i:s\Z'));

        // Case 2: New preview, then concurrent dependency edge B->C added -> apply must fail with Conflict and NOT change A.
        $preview2 = $previewAction->execute(
            new PreviewTaskScheduleInput($taskA, ['plannedStartAt' => '2026-12-22T06:00:00Z', 'estimatedSeconds' => 7200], zone: 'UTC'),
            $this->ctx(),
        )->items;

        $this->insertDependency($taskB, $taskC, 'FS', 0);

        try {
            $_ = $applyAction->execute(
                new ApplyTaskScheduleInput($taskA, $preview2['planToken'], $preview2['versions']),
                $this->ctx('f54-graph-'.OperationId::generate()),
            );
            self::fail('Expected DomainProblem Conflict on graph change.');
        } catch (DomainProblem $e) {
            self::assertSame(ProblemCategory::Conflict, $e->category);
            self::assertSame('tasks.schedule_graph_changed', $e->errorCode);
        }

        $rowAAfter = $this->fetchTask($taskA);
        self::assertSame(1, (int) $rowAAfter->version);
        self::assertSame('2026-12-21T06:00:00Z', (new DateTimeImmutable((string) $rowAAfter->planned_start_at))->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d\TH:i:s\Z'));
    }

    public function test_cycle_and_hidden_predecessor_block_schedule_without_modifying_dates(): void
    {
        $taskA = $this->insertTask('Cycle A', '2026-12-21T06:00:00Z', 3600, '2026-12-30T15:00:00Z');
        $taskB = $this->insertTask('Cycle B', '2026-12-21T08:00:00Z', 3600, '2026-12-30T15:00:00Z');
        $this->insertDependency($taskA, $taskB, 'FS', 0);
        $this->insertDependency($taskB, $taskA, 'FS', 0);

        $previewAction = new PreviewTaskScheduleAction($this->scopedDb(), $this->scheduleRepo());

        try {
            $_ = $previewAction->execute(
                new PreviewTaskScheduleInput($taskA, ['plannedStartAt' => '2026-12-22T06:00:00Z', 'estimatedSeconds' => 3600], zone: 'UTC'),
                $this->ctx(),
            );
            self::fail('Expected cycle detection failure.');
        } catch (DomainProblem $e) {
            self::assertSame('tasks.dependency_cycle_detected', $e->errorCode);
        }

        // Remove cycle edge B->A, test hidden predecessor blocking.
        $this->inCompany(function (ConnectionInterface $db) use ($taskB, $taskA): void {
            $db->table('tasks.tsk_dependencies')
                ->where('company_id', $this->companyId)
                ->where('predecessor_task_id', $taskB)
                ->where('successor_task_id', $taskA)
                ->delete();
        });

        try {
            $_ = $previewAction->execute(
                new PreviewTaskScheduleInput($taskB, ['plannedStartAt' => '2026-12-22T06:00:00Z', 'estimatedSeconds' => 3600], zone: 'UTC'),
                $this->ctx(),
                static fn (array $task): bool => $task['id'] !== $taskA,
            );
            self::fail('Expected hidden predecessor authorization failure.');
        } catch (DomainProblem $e) {
            self::assertSame(ProblemCategory::Authorization, $e->category);
            self::assertSame('tasks.schedule_hidden_dependency', $e->errorCode);
        }
    }

    public function test_recurrence_detach_occurrence_and_idempotent_materialization(): void
    {
        $repo = new PgRecurrenceRepository();
        $ruleId = '';
        $occ1Id = '';
        $occ2Id = '';

        $this->inCompany(function (ConnectionInterface $db) use ($repo, &$ruleId, &$occ1Id, &$occ2Id): void {
            $ruleId = $repo->create($db, $this->companyId, $this->actorId, [
                'project_id' => $this->projectId,
                'title' => 'Weekly Sync',
                'description' => 'Initial description',
                'rfc5545_rrule' => 'FREQ=WEEKLY;BYDAY=MO',
                'tz_name' => 'Europe/Moscow',
                'wall_time' => '10:00:00',
                'anchor_local_date' => '2026-12-21',
                'catchup_policy' => 'skip_missed',
                'window_days' => 30,
            ]);
            $rule = $repo->find($db, $this->companyId, $ruleId);
            self::assertNotNull($rule);

            // First materialization inserts; exact retry does not duplicate.
            $r1 = $repo->insertOccurrence($db, $rule, '2026-12-21', new DateTimeImmutable('2026-12-21T07:00:00Z'));
            $r1Dup = $repo->insertOccurrence($db, $rule, '2026-12-21', new DateTimeImmutable('2026-12-21T07:00:00Z'));
            self::assertTrue($r1['was_inserted']);
            self::assertFalse($r1Dup['was_inserted']);
            self::assertSame($r1['id'], $r1Dup['id']);
            $occ1Id = $r1['id'];

            $r2 = $repo->insertOccurrence($db, $rule, '2026-12-28', new DateTimeImmutable('2026-12-28T07:00:00Z'));
            $occ2Id = $r2['id'];

            // Detach single occurrence 2026-12-21.
            $detachedCount = $repo->detachOccurrence($db, $rule, '2026-12-21', ['title' => 'Detached Sync']);
            self::assertSame(1, $detachedCount);

            // Update future series -> detached occurrence must keep its own title.
            $repo->update($db, $rule, ['title' => 'Updated Future Sync']);
        });

        $occ1 = $this->fetchTask($occ1Id);
        $occ2 = $this->fetchTask($occ2Id);

        self::assertTrue((bool) $occ1->recurrence_detached);
        self::assertSame('Detached Sync', $occ1->title);
        self::assertFalse((bool) $occ2->recurrence_detached);
        self::assertSame('Updated Future Sync', $occ2->title);
    }

    private function insertTask(string $title, string $plannedStartIso, int $estimatedSeconds, string $dueIso): string
    {
        $id = OperationId::generate();
        $this->inCompany(function (ConnectionInterface $db) use ($id, $title, $plannedStartIso, $estimatedSeconds, $dueIso): void {
            $db->table('tasks.tsk_tasks')->insert([
                'id' => $id,
                'company_id' => $this->companyId,
                'project_id' => $this->projectId,
                'title' => $title,
                'author_id' => $this->actorId,
                'assignee_id' => $this->actorId,
                'planned_start_at' => $plannedStartIso,
                'estimated_seconds' => $estimatedSeconds,
                'due_at' => $dueIso,
                'status' => 'open',
                'version' => 1,
            ]);
        });

        return $id;
    }

    private function insertDependency(string $predId, string $succId, string $type, int $lagMinutes): void
    {
        $this->inCompany(function (ConnectionInterface $db) use ($predId, $succId, $type, $lagMinutes): void {
            $db->table('tasks.tsk_dependencies')->insert([
                'company_id' => $this->companyId,
                'project_id' => $this->projectId,
                'predecessor_task_id' => $predId,
                'successor_task_id' => $succId,
                'dependency_type' => $type,
                'lag_minutes' => $lagMinutes,
            ]);
        });
    }

    private function fetchTask(string $id): object
    {
        $row = null;
        $this->inCompany(function (ConnectionInterface $db) use ($id, &$row): void {
            $row = $db->table('tasks.tsk_tasks')->where('company_id', $this->companyId)->where('id', $id)->first();
        });
        self::assertNotNull($row);

        return $row;
    }

    private function scopedDb(): ScopedDatabasePort
    {
        $db = $this->db();
        $companyId = $this->companyId;
        $actorId = $this->actorId;
        $accountId = $this->accountId;

        return new class($db, $accountId, $companyId, $actorId) implements ScopedDatabasePort {
            public function __construct(
                private PostgresConnection $conn,
                private string $accountId,
                private string $companyId,
                private string $actorId,
            ) {}

            public function connection(): \Illuminate\Database\Connection
            {
                return $this->conn;
            }

            public function isActive(): bool
            {
                return true;
            }

            public function scope(): \FlexChassis\Kernel\Scope\ScopeContext
            {
                return \FlexChassis\Kernel\Scope\ScopeContext::forCompany(
                    $this->accountId,
                    $this->companyId,
                    $this->actorId,
                );
            }

            public function run(callable $callback): mixed
            {
                return $this->conn->transaction(function () use ($callback): mixed {
                    $this->conn->statement("SELECT set_config('app.account_id', ?, true)", [$this->accountId]);
                    $this->conn->statement("SELECT set_config('app.company_id', ?, true)", [$this->companyId]);
                    $this->conn->statement("SELECT set_config('app.actor_id', ?, true)", [$this->actorId]);
                    $this->conn->statement("SELECT set_config('app.active_company_id', ?, true)", [$this->companyId]);

                    return $callback();
                });
            }
        };
    }

    private function scheduleRepo(): PreviewTaskScheduleRepository
    {
        return new PreviewTaskScheduleRepository($this->scopedDb());
    }

    private function ctx(?string $idempotencyKey = null): OperationContext
    {
        return new OperationContext(
            accountId: UuidV7::fromString($this->accountId),
            activeCompanyId: UuidV7::fromString($this->companyId),
            companyMode: 'scoped',
            visibleCompanyIds: [$this->companyId],
            actorUserId: UuidV7::fromString($this->actorId),
            activeRoleId: null,
            orgScopeLtree: null,
            licensedAppSlots: [],
            policyEpoch: 1,
            operationId: UuidV7::fromString(OperationId::generate()),
            idempotencyKey: $idempotencyKey,
            traceparent: '00-'.bin2hex(random_bytes(16)).'-'.bin2hex(random_bytes(8)).'-01',
            deadlineMonotonicNs: hrtime(true) + 5_000_000_000,
            channel: 'rest',
        );
    }

    private function inCompany(callable $fn): void
    {
        $db = $this->db();
        $db->transaction(function () use ($db, $fn): void {
            $db->statement("SELECT set_config('app.account_id', ?, true)", [$this->accountId]);
            $db->statement("SELECT set_config('app.company_id', ?, true)", [$this->companyId]);
            $db->statement("SELECT set_config('app.actor_id', ?, true)", [$this->actorId]);
            $db->statement("SELECT set_config('app.active_company_id', ?, true)", [$this->companyId]);
            $fn($db);
        });
    }
}
