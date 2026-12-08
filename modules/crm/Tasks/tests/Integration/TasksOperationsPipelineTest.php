<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Tasks\Tests\Integration;

use Closure;
use FlexChassis\Kernel\Database\RlsPolicyBuilder;
use FlexChassis\Kernel\Identifiers\UuidV7 as KernelUuidV7;
use FlexCrm\Modules\Tasks\Application\Actions\ChecklistItemPatchInput;
use FlexCrm\Modules\Tasks\Application\Actions\CreateTaskAction;
use FlexCrm\Modules\Tasks\Application\Actions\CreateTaskInput;
use FlexCrm\Modules\Tasks\Application\Actions\DeleteTaskAction;
use FlexCrm\Modules\Tasks\Application\Actions\DeleteTaskInput;
use FlexCrm\Modules\Tasks\Application\Actions\TransitionTaskStatusAction;
use FlexCrm\Modules\Tasks\Application\Actions\TransitionTaskStatusInput;
use FlexCrm\Modules\Tasks\Application\Actions\UpdateTaskAction;
use FlexCrm\Modules\Tasks\Application\Actions\UpdateTaskChecklistAction;
use FlexCrm\Modules\Tasks\Application\Actions\UpdateTaskChecklistInput;
use FlexCrm\Modules\Tasks\Application\Actions\UpdateTaskInput;
use FlexCrm\Modules\Tasks\Application\Queries\GetTaskCardInput;
use FlexCrm\Modules\Tasks\Application\Queries\GetTaskCardQuery;
use FlexCrm\Modules\Tasks\Domain\Contracts\ChecklistRepository;
use FlexCrm\Modules\Tasks\Domain\Contracts\TaskRepository;
use FlexCrm\Modules\Tasks\Domain\Entities\Checklist;
use FlexCrm\Modules\Tasks\Domain\Entities\ChecklistItem;
use FlexCrm\Modules\Tasks\Domain\Entities\Task;
use FlexCrm\Modules\Tasks\Domain\Enums\TaskStatus;
use FlexCrm\Modules\Tasks\Infrastructure\Persistence\Pg\PgTaskRepository;
use FlexCrm\Modules\Tasks\Infrastructure\TasksModuleManifest;
use FlexCrm\Sdk\Attributes\ExposeMcp;
use FlexCrm\Sdk\Operations\OperationContext;
use FlexCrm\Sdk\ValueObjects\UuidV7;
use Illuminate\Database\ConnectionInterface;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use ReflectionMethod;

require_once dirname(__DIR__).'/Unit/bootstrap.php';

final class TasksOperationsPipelineTest extends TestCase
{
    private const string ACCOUNT_ID = '0194f3a0-1000-7000-8000-000000000001';
    private const string COMPANY_ID = '0194f3a0-1000-7000-8000-000000000002';
    private const string ACTOR_ID = '0194f3a0-1000-7000-8000-000000000003';
    private const string PROJECT_BOARD_ID = '0194f3a0-7000-7000-8000-000000000001';
    private const string PERSONAL_BOARD_ID = '0194f3a0-7000-7000-8000-000000000002';

    public function test_independent_board_positions_do_not_mutate_tasks_table(): void
    {
        $mutationsToTasks = 0;
        /** @var array<string, array<string, mixed>> $tasksTable */
        $tasksTable = [];
        /** @var list<array{board_id: string, entity_id: string, company_id: string, column_id: string, rank_key: string, sprint_id: ?string}> $boardPositions */
        $boardPositions = [];

        $conn = $this->createPgSimConnection($tasksTable, $boardPositions, $mutationsToTasks);
        $pgTasks = new PgTaskRepository($conn);
        $ctx = $this->makeContext();

        $createAction = new CreateTaskAction($pgTasks);
        $created = $createAction->execute(new CreateTaskInput(
            title: 'Ship E7.2 Tasks polish',
            estimatedSeconds: 7200,
        ), $ctx);

        self::assertSame(1, $mutationsToTasks);
        self::assertSame('open', $created->status);
        self::assertSame(7200, $created->estimatedSeconds);
        self::assertArrayNotHasKey('kanban_rank', $tasksTable[$created->taskId]);

        // Place the same task on two independent boards (Project board and "Мой план")
        $boardPositions[] = [
            'board_id' => self::PROJECT_BOARD_ID,
            'entity_id' => $created->taskId,
            'company_id' => self::COMPANY_ID,
            'column_id' => '0194f3a0-8000-7000-8000-000000000011',
            'rank_key' => '00000V',
            'sprint_id' => '0194f3a0-9000-7000-8000-000000000001',
        ];
        $boardPositions[] = [
            'board_id' => self::PERSONAL_BOARD_ID,
            'entity_id' => $created->taskId,
            'company_id' => self::COMPANY_ID,
            'column_id' => '0194f3a0-8000-7000-8000-000000000022',
            'rank_key' => '0000zz',
            'sprint_id' => null,
        ];

        $getCard = new GetTaskCardQuery($pgTasks);
        $card = $getCard->execute(new GetTaskCardInput($created->taskId), $ctx);

        self::assertSame(1, $mutationsToTasks, 'Reading or moving board positions must never mutate tasks.tsk_tasks.');
        self::assertCount(2, $card->boardPositions);
        self::assertSame(self::PROJECT_BOARD_ID, $card->boardPositions[0]->boardId);
        self::assertSame('00000V', $card->boardPositions[0]->rankKey);
        self::assertSame(self::PERSONAL_BOARD_ID, $card->boardPositions[1]->boardId);
        self::assertSame('0000zz', $card->boardPositions[1]->rankKey);
    }

    public function test_full_lifecycle_checklist_dod_transition_and_hitl_delete(): void
    {
        $mutationsToTasks = 0;
        $tasksTable = [];
        $boardPositions = [];
        $conn = $this->createPgSimConnection($tasksTable, $boardPositions, $mutationsToTasks);
        $pgTasks = new PgTaskRepository($conn);
        $checklistRepo = new class implements ChecklistRepository {
            /** @var array<string, list<ChecklistItem>> */
            private array $items = [];
            public function findByTask(string $companyId, string $taskId): Checklist
            {
                return new Checklist($taskId, $companyId, $this->items[$taskId] ?? []);
            }
            public function saveItems(string $companyId, string $taskId, array $items): Checklist
            {
                return new Checklist($taskId, $companyId, $this->items[$taskId] = $items);
            }
        };

        $ctx = $this->makeContext();
        $created = (new CreateTaskAction($pgTasks))->execute(new CreateTaskInput('Complete pipeline'), $ctx);

        $updated = (new UpdateTaskAction($pgTasks))->execute(new UpdateTaskInput(
            taskId: $created->taskId,
            expectedVersion: $created->version,
            title: 'Complete pipeline v2',
            estimatedSeconds: 3600,
        ), $ctx);
        self::assertSame(2, $updated->version);

        $checklistAction = new UpdateTaskChecklistAction($pgTasks, $checklistRepo);
        $clOut = $checklistAction->execute(new UpdateTaskChecklistInput(
            taskId: $created->taskId,
            items: [new ChecklistItemPatchInput('Verify DoD', isCompleted: true, isMandatory: true)],
        ), $ctx);
        self::assertSame(0, $clOut->incompleteMandatoryCount);

        $transition = new TransitionTaskStatusAction($pgTasks, $checklistRepo);
        $inProgress = $transition->execute(new TransitionTaskStatusInput($created->taskId, TaskStatus::InProgress, 2), $ctx);
        self::assertSame('in_progress', $inProgress->currentStatus);

        $done = $transition->execute(new TransitionTaskStatusInput($created->taskId, TaskStatus::Done, $inProgress->newVersion), $ctx);
        self::assertSame('done', $done->currentStatus);

        $deleteCtx = $this->makeContext(idempotencyKey: 'at1:approved-delete-ticket');
        $deleted = (new DeleteTaskAction($pgTasks))->execute(new DeleteTaskInput($created->taskId, $done->newVersion), $deleteCtx);
        self::assertTrue($deleted->deleted);
    }

    public function test_migration_drops_kanban_rank_and_applies_four_policy_initplan_rls_and_manifest_declares_14_mcp_tools(): void
    {
        $migration = require dirname(__DIR__, 2).'/src/Infrastructure/Migrations/2026_12_01_000702_polish_tasks_schema_no_kanban_rank.php';
        $emittedSql = [];
        $recordingConn = $this->createSqlRecordingConnection($emittedSql);
        $upTenant = new ReflectionMethod($migration, 'upTenant');
        $upTenant->invoke($migration, $recordingConn, new RlsPolicyBuilder($recordingConn, 'tasks'));

        $joined = implode("\n", $emittedSql);
        self::assertStringContainsString('DROP COLUMN IF EXISTS kanban_rank', $joined);
        self::assertStringContainsString('ENABLE ROW LEVEL SECURITY', $joined);
        self::assertStringContainsString('FORCE ROW LEVEL SECURITY', $joined);
        self::assertStringContainsString('flexcrm.account_id', $joined);
        self::assertStringContainsString('flexcrm.active_company_id', $joined);
        self::assertStringContainsString('FOR SELECT TO', $joined);
        self::assertStringContainsString('FOR INSERT TO', $joined);
        self::assertStringContainsString('FOR UPDATE TO', $joined);
        self::assertStringContainsString('FOR DELETE TO', $joined);

        $manifest = new TasksModuleManifest();
        $ops = $manifest->operationClasses();
        self::assertCount(15, $ops);
        self::assertCount(2, $manifest->eventConsumers());

        $mcpNames = [];
        foreach ($ops as $opClass) {
            $ref = new ReflectionClass($opClass);
            $attrs = $ref->getAttributes(ExposeMcp::class);
            if ($attrs !== []) {
                /** @var ExposeMcp $mcp */
                $mcp = $attrs[0]->newInstance();
                self::assertMatchesRegularExpression('/\A(?!mcp__)[a-z][a-z0-9_]{2,63}\z/', $mcp->name);
                self::assertStringNotContainsString('.', $mcp->name);
                $mcpNames[] = $mcp->name;
            }
        }
        self::assertCount(14, $mcpNames);
    }

    /**
     * @param array<string, array<string, mixed>> $tasksTable
     * @param list<array{board_id: string, entity_id: string, company_id: string, column_id: string, rank_key: string, sprint_id: ?string}> $boardPositions
     */
    private function createPgSimConnection(array &$tasksTable, array &$boardPositions, int &$taskMutations): ConnectionInterface
    {
        $conn = $this->createStub(ConnectionInterface::class);
        $conn->method('scalar')->willReturn('tsk_tasks');

        $conn->method('selectOne')->willReturnCallback(
            static function (string $query, array $bindings = []) use (&$tasksTable, &$taskMutations): ?object {
                if (str_contains($query, 'INSERT INTO tasks.tsk_tasks')) {
                    ++$taskMutations;
                    $id = (string) $bindings[0];
                    $row = [
                        'id' => $id,
                        'company_id' => (string) $bindings[1],
                        'project_id' => $bindings[2],
                        'stage_id' => $bindings[3],
                        'sprint_id' => $bindings[4],
                        'parent_task_id' => $bindings[5],
                        'task_type_id' => $bindings[6],
                        'title' => (string) $bindings[7],
                        'description' => $bindings[8],
                        'status' => (string) $bindings[9],
                        'priority' => (int) $bindings[10],
                        'requires_acceptance' => (bool) $bindings[11],
                        'author_id' => (string) $bindings[12],
                        'assignee_id' => $bindings[13],
                        'planned_start_at' => $bindings[14],
                        'due_at' => $bindings[15],
                        'estimated_seconds' => (int) $bindings[16],
                        'logged_seconds' => (int) $bindings[17],
                        'custom_data' => (string) $bindings[18],
                        'version' => (int) $bindings[19],
                        'deleted_at' => null,
                    ];
                    $tasksTable[$id] = $row;

                    return (object) $row;
                }

                if (str_contains($query, 'SELECT * FROM tasks.tsk_tasks')) {
                    $companyId = (string) $bindings[0];
                    $taskId = (string) $bindings[1];
                    $row = $tasksTable[$taskId] ?? null;
                    if ($row === null || $row['company_id'] !== $companyId || $row['deleted_at'] !== null) {
                        return null;
                    }

                    return (object) $row;
                }

                if (str_contains($query, 'UPDATE tasks.tsk_tasks') && str_contains($query, 'deleted_at = pg_catalog.clock_timestamp()')) {
                    ++$taskMutations;
                    $companyId = (string) $bindings[0];
                    $taskId = (string) $bindings[1];
                    $expectedVersion = (int) $bindings[2];
                    $row = $tasksTable[$taskId] ?? null;
                    if ($row === null || $row['company_id'] !== $companyId || $row['version'] !== $expectedVersion || $row['deleted_at'] !== null) {
                        return null;
                    }
                    $row['deleted_at'] = gmdate('c');
                    $row['version'] = $expectedVersion + 1;
                    $tasksTable[$taskId] = $row;

                    return (object) ['version' => $row['version']];
                }

                if (str_contains($query, 'UPDATE tasks.tsk_tasks') && str_contains($query, 'SET status = ?')) {
                    ++$taskMutations;
                    $companyId = (string) $bindings[2];
                    $taskId = (string) $bindings[3];
                    $expectedVersion = (int) $bindings[4];
                    $row = $tasksTable[$taskId] ?? null;
                    if ($row === null || $row['company_id'] !== $companyId || $row['version'] !== $expectedVersion || $row['deleted_at'] !== null) {
                        return null;
                    }
                    $row['status'] = (string) $bindings[0];
                    $row['completed_at'] = $bindings[1];
                    $row['version'] = $expectedVersion + 1;
                    $tasksTable[$taskId] = $row;

                    return (object) $row;
                }

                if (str_contains($query, 'UPDATE tasks.tsk_tasks')) {
                    ++$taskMutations;
                    $companyId = (string) $bindings[12];
                    $taskId = (string) $bindings[13];
                    $expectedVersion = (int) $bindings[14];
                    $row = $tasksTable[$taskId] ?? null;
                    if ($row === null || $row['company_id'] !== $companyId || $row['version'] !== $expectedVersion || $row['deleted_at'] !== null) {
                        return null;
                    }
                    $row['title'] = (string) $bindings[0];
                    $row['description'] = $bindings[1];
                    $row['priority'] = (int) $bindings[2];
                    $row['project_id'] = $bindings[3];
                    $row['sprint_id'] = $bindings[4];
                    $row['stage_id'] = $bindings[5];
                    $row['assignee_id'] = $bindings[6];
                    $row['planned_start_at'] = $bindings[7];
                    $row['due_at'] = $bindings[8];
                    $row['estimated_seconds'] = (int) $bindings[9];
                    $row['completed_at'] = $bindings[10];
                    $row['custom_data'] = (string) $bindings[11];
                    $row['version'] = $expectedVersion + 1;
                    $tasksTable[$taskId] = $row;

                    return (object) $row;
                }

                return null;
            },
        );

        $conn->method('select')->willReturnCallback(
            static function (string $query, array $bindings = []) use (&$boardPositions): array {
                if (str_contains($query, 'FROM boards.board_card_positions')) {
                    $companyId = (string) $bindings[0];
                    $taskId = (string) $bindings[1];
                    $out = [];
                    foreach ($boardPositions as $pos) {
                        if ($pos['company_id'] === $companyId && $pos['entity_id'] === $taskId) {
                            $out[] = (object) $pos;
                        }
                    }

                    return $out;
                }

                return [];
            },
        );

        return $conn;
    }

    /**
     * @param list<string> $emittedSql
     */
    private function createSqlRecordingConnection(array &$emittedSql): ConnectionInterface
    {
        $conn = $this->createStub(ConnectionInterface::class);
        $conn->method('unprepared')->willReturnCallback(static function (string $sql) use (&$emittedSql): bool {
            $emittedSql[] = $sql;

            return true;
        });
        $conn->method('statement')->willReturnCallback(static function (string $sql) use (&$emittedSql): bool {
            $emittedSql[] = $sql;

            return true;
        });

        return $conn;
    }

    private function makeContext(?string $idempotencyKey = null): OperationContext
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
            idempotencyKey: $idempotencyKey,
            traceparent: '00-aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa-bbbbbbbbbbbbbbbb-01',
            deadlineMonotonicNs: (int) hrtime(true) + 5_000_000_000,
            channel: 'in_process',
        );
    }
}
