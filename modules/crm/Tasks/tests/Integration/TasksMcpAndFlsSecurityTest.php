<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Tasks\Tests\Integration;

use FlexChassis\Kernel\Identifiers\UuidV7 as KernelUuidV7;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexCrm\Modules\Tasks\Application\Actions\DeleteTaskAction;
use FlexCrm\Modules\Tasks\Application\Actions\DeleteTaskInput;
use FlexCrm\Modules\Tasks\Application\Actions\ScheduleWakeupAction;
use FlexCrm\Modules\Tasks\Application\Actions\ScheduleWakeupInput;
use FlexCrm\Modules\Tasks\Application\Actions\UpdateTaskAction;
use FlexCrm\Modules\Tasks\Application\Actions\UpdateTaskInput;
use FlexCrm\Modules\Tasks\Application\Queries\GetTaskCardInput;
use FlexCrm\Modules\Tasks\Application\Queries\GetTaskCardQuery;
use FlexCrm\Modules\Tasks\Application\Queries\SearchTasksInput;
use FlexCrm\Modules\Tasks\Application\Queries\SearchTasksQuery;
use FlexCrm\Modules\Tasks\Domain\Contracts\WakeupScheduler;
use FlexCrm\Modules\Tasks\Infrastructure\Persistence\Pg\PgTaskRepository;
use FlexCrm\Sdk\Operations\OperationContext;
use FlexCrm\Sdk\ValueObjects\UuidV7;
use Illuminate\Database\ConnectionInterface;
use PHPUnit\Framework\TestCase;

require_once dirname(__DIR__).'/Unit/bootstrap.php';

final class TasksMcpAndFlsSecurityTest extends TestCase
{
    private const string ACCOUNT_A = '0194f3a0-1000-7000-8000-000000000001';
    private const string COMPANY_A = '0194f3a0-1000-7000-8000-000000000002';
    private const string ACTOR_A = '0194f3a0-1000-7000-8000-000000000003';

    private const string ACCOUNT_B = '0194f3a0-2000-7000-8000-000000000001';
    private const string COMPANY_B = '0194f3a0-2000-7000-8000-000000000002';
    private const string ACTOR_B = '0194f3a0-2000-7000-8000-000000000003';

    private const string TASK_A = '0194f3a0-3000-7000-8000-0000000000aa';

    public function test_delete_task_without_confirmation_gate_ticket_fails_closed(): void
    {
        $repo = new PgTaskRepository($this->createRlsSimConnection(self::COMPANY_A));
        $deleteAction = new DeleteTaskAction($repo);

        // Missing at1: ticket => fail-closed 428
        try {
            $ignored = $deleteAction->execute(new DeleteTaskInput(self::TASK_A, 2), $this->makeContext(self::ACCOUNT_A, self::COMPANY_A, self::ACTOR_A));
            unset($ignored);
            self::fail('Expected DeleteTaskAction without at1: ticket to fail closed.');
        } catch (DomainProblem $problem) {
            self::assertContains($problem->httpStatus(), [403, 428]);
            self::assertSame('tasks.confirmation_required', $problem->errorCode);
        }
    }

    public function test_update_task_with_stale_if_match_returns_409_version_conflict(): void
    {
        $repo = new PgTaskRepository($this->createRlsSimConnection(self::COMPANY_A));
        $updateAction = new UpdateTaskAction($repo);

        try {
            $ignored = $updateAction->execute(new UpdateTaskInput(
                taskId: self::TASK_A,
                expectedVersion: 1, // stored version is 2
                title: 'Stale update',
            ), $this->makeContext(self::ACCOUNT_A, self::COMPANY_A, self::ACTOR_A));
            unset($ignored);
            self::fail('Expected stale expectedVersion to trigger 409 tasks.version_conflict.');
        } catch (DomainProblem $problem) {
            self::assertSame(409, $problem->httpStatus());
            self::assertSame('tasks.version_conflict', $problem->errorCode);
        }
    }

    public function test_cross_tenant_read_and_fls_anti_oracle_leak_zero_rows(): void
    {
        $gucActiveCompany = self::COMPANY_B;
        $conn = $this->createRlsSimConnection($gucActiveCompany);
        $repo = new PgTaskRepository($conn);

        $flsResolver = static fn (OperationContext $ctx): array => [
            'hidden' => ['estimated_seconds'],
            'masked' => ['assignee_user_id'],
        ];

        $searchQuery = new SearchTasksQuery($repo, $flsResolver);
        $getCardQuery = new GetTaskCardQuery($repo, $flsResolver);

        // Tenant B tries to read Tenant A task via SearchTasksQuery & GetTaskCardQuery (MCP channel) => 0 leaks
        $ctxB = $this->makeContext(self::ACCOUNT_B, self::COMPANY_B, self::ACTOR_B, channel: 'mcp');
        $searchOut = $searchQuery->execute(new SearchTasksInput(query: 'Confidential'), $ctxB);
        self::assertSame([], $searchOut->items);

        try {
            $ignored = $getCardQuery->execute(new GetTaskCardInput(self::TASK_A), $ctxB);
            unset($ignored);
            self::fail('Expected cross-tenant GetTaskCardQuery to return 404 tasks.task_not_found.');
        } catch (DomainProblem $problem) {
            self::assertSame(404, $problem->httpStatus());
            self::assertSame('tasks.task_not_found', $problem->errorCode);
        }

        // Tenant A reading own task sees masked assignee and redacted estimated_seconds; filtering on hidden field is blocked
        $gucActiveCompany = self::COMPANY_A;
        $connA = $this->createRlsSimConnection(self::COMPANY_A);
        $repoA = new PgTaskRepository($connA);
        $ctxA = $this->makeContext(self::ACCOUNT_A, self::COMPANY_A, self::ACTOR_A, channel: 'mcp');

        $cardA = (new GetTaskCardQuery($repoA, $flsResolver))->execute(new GetTaskCardInput(self::TASK_A), $ctxA);
        self::assertSame('***', $cardA->assigneeUserId);
        self::assertSame(0, $cardA->estimatedSeconds);
        self::assertContains('estimated_seconds', $cardA->flsMaskedFields);
        self::assertContains('assignee_user_id', $cardA->flsMaskedFields);

        try {
            $ignored = (new SearchTasksQuery($repoA, $flsResolver))->execute(
                new SearchTasksInput(filterField: 'estimated_seconds'),
                $ctxA,
            );
            unset($ignored);
            self::fail('Expected anti-oracle FLS to block filtering on hidden field.');
        } catch (DomainProblem $problem) {
            self::assertSame(403, $problem->httpStatus());
            self::assertSame('tasks.fls_filter_forbidden', $problem->errorCode);
        }
    }

    public function test_wire_schedule_wakeup_rejects_unauthorized_caller_cell(): void
    {
        $scheduler = $this->createStub(WakeupScheduler::class);
        $action = new ScheduleWakeupAction($scheduler);
        $ctx = $this->makeContext(self::ACCOUNT_A, self::COMPANY_A, self::ACTOR_A, channel: 'wire', callerCell: 'messenger');

        try {
            $ignored = $action->execute(new ScheduleWakeupInput(
                wakeupType: 'tasks.due_reminder',
                dedupeKey: 'k1',
                entityType: 'tasks.task',
                entityId: self::TASK_A,
                dueAtIso8601: '2026-12-10T10:00:00Z',
            ), $ctx);
            unset($ignored);
            self::fail('Expected ScheduleWakeupAction to reject non-crm caller.');
        } catch (DomainProblem $problem) {
            self::assertSame(403, $problem->httpStatus());
            self::assertSame('tasks.wire_caller_forbidden', $problem->errorCode);
        }
    }

    private function createRlsSimConnection(string $rlsActiveCompany): ConnectionInterface
    {
        $rows = [
            [
                'id' => self::TASK_A,
                'company_id' => self::COMPANY_A,
                'project_id' => null,
                'stage_id' => null,
                'sprint_id' => null,
                'parent_task_id' => null,
                'task_type_id' => null,
                'title' => 'Confidential A',
                'description' => 'Tenant A secret',
                'status' => 'open',
                'priority' => 2,
                'requires_acceptance' => false,
                'author_id' => self::ACTOR_A,
                'assignee_id' => self::ACTOR_A,
                'estimated_seconds' => 3600,
                'logged_seconds' => 600,
                'custom_data' => '{}',
                'version' => 2,
                'deleted_at' => null,
            ],
        ];

        $conn = $this->createStub(ConnectionInterface::class);
        $conn->method('scalar')->willReturn('tsk_tasks');
        $conn->method('select')->willReturnCallback(
            static function (string $query, array $bindings = []) use ($rows, $rlsActiveCompany): array {
                if (str_contains($query, 'FROM tasks.tsk_tasks')) {
                    $reqCompany = (string) $bindings[0];
                    $out = [];
                    foreach ($rows as $row) {
                        if ($row['company_id'] === $rlsActiveCompany && $row['company_id'] === $reqCompany && $row['deleted_at'] === null) {
                            $out[] = (object) $row;
                        }
                    }

                    return $out;
                }

                return [];
            },
        );
        $conn->method('selectOne')->willReturnCallback(
            static function (string $query, array $bindings = []) use ($rows, $rlsActiveCompany): ?object {
                if (str_contains($query, 'SELECT * FROM tasks.tsk_tasks')) {
                    $reqCompany = (string) $bindings[0];
                    $taskId = (string) $bindings[1];
                    foreach ($rows as $row) {
                        if ($row['id'] === $taskId && $row['company_id'] === $rlsActiveCompany && $row['company_id'] === $reqCompany) {
                            return (object) $row;
                        }
                    }
                }

                return null;
            },
        );

        return $conn;
    }

    private function makeContext(
        string $accountId,
        string $companyId,
        string $actorId,
        string $channel = 'in_process',
        ?string $callerCell = null,
    ): OperationContext {
        return new OperationContext(
            accountId: UuidV7::fromString($accountId),
            activeCompanyId: UuidV7::fromString($companyId),
            companyMode: 'company',
            visibleCompanyIds: [$companyId],
            actorUserId: UuidV7::fromString($actorId),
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
