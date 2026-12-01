<?php

declare(strict_types=1);

namespace FlexCrm\Modules\DynamicProcesses\Tests\Integration;

use DateTimeImmutable;
use FlexChassis\Outbox\Intent\UuidV7;
use FlexCrm\Modules\DynamicProcesses\Application\Approval\AbsenceLookup;
use FlexCrm\Modules\DynamicProcesses\Application\Approval\ApproverDirectory;
use FlexCrm\Modules\DynamicProcesses\Application\Draft\Actions\SaveWorkflowDraftAction;
use FlexCrm\Modules\DynamicProcesses\Application\Publish\Actions\PublishWorkflowAction;
use FlexCrm\Modules\DynamicProcesses\Application\Wakeups\Services\WorkflowWakeupHandler;
use FlexCrm\Modules\DynamicProcesses\Application\Wakeups\WorkflowWakeups;
use FlexCrm\Modules\DynamicProcesses\Contracts\WorkflowRuntimePort;
use FlexCrm\Modules\DynamicProcesses\Contracts\WorkflowSignalPort;
use FlexCrm\Modules\DynamicProcesses\Domain\Runtime\WorkflowProblem;
use FlexCrm\Modules\Tasks\Application\Wakeup\Actions\ExecuteWakeupAction;
use FlexCrm\Modules\Tasks\Contracts\WakeupContext;
use FlexCrm\Modules\Tasks\Domain\Wakeup\WakeupTypeRegistry;
use FlexCrm\Modules\Tasks\Infrastructure\Wakeup\Repositories\WakeupClaimer;
use Illuminate\Container\Container;
use Illuminate\Database\PostgresConnection;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use Throwable;

require_once __DIR__.'/WorkflowPostgresTestCase.php';

#[Group('pg19')]
final class WeightedQuorumOooSodAndRaceTest extends WorkflowPostgresTestCase
{
    #[DataProvider('topologies')]
    public function testAcceptedVotesAdvanceExactlyOnceAndCancelRemaining(string $topology, int $votes): void
    {
        $users = [UuidV7::generate(), UuidV7::generate(), UuidV7::generate()];
        [$instance, $step, $slots] = $this->approval($topology, $users);
        for ($i = 0; $i < $votes; $i++) {
            $service = $this->withDirectory($this->container($users[$i]))->make(WorkflowSignalPort::class);
            $decision = $service->signalApprovalDecision($step, $slots[$i]->id, true, 'vote-'.$i);
            self::assertSame($i === $votes - 1 ? 'approved' : 'pending', $decision['status']);
        }
        $this->tenantTx($this->runtime, function (PostgresConnection $db) use ($instance, $step, $votes): void {
            self::assertSame(1, $db->table('tasks.proc_steps')->where('instance_id', $instance)->where('node_id', 'end')->count());
            self::assertSame(3 - $votes, $db->table('tasks.proc_approval_assignments')->where('approval_step_id', $step)
                ->where('status', 'cancelled_short_circuit')->count());
        });
    }

    public static function topologies(): iterable
    {
        yield 'sequential' => ['sequential', 3];
        yield 'parallel all' => ['parallel_all', 3];
        yield 'parallel any' => ['parallel_any', 1];
        yield '2 of 3 quorum' => ['quorum', 2];
    }

    public function testEmptySoDChainAndOutOfOfficeCycleOpenIncidents(): void
    {
        $definition = $this->definition();
        $drafts = $this->container($this->actor)->make(SaveWorkflowDraftAction::class);
        $drafts->studio($definition, 0, $this->graph(['type' => 'approval', 'approvers' => [['type' => 'department_head']]]));
        $this->container(UuidV7::generate())->make(PublishWorkflowAction::class)->execute($definition, 1);
        $app = $this->container($this->actor);
        $directory = $this->createStub(ApproverDirectory::class);
        $directory->method('candidates')->willReturn([$this->actor]);
        $directory->method('isActive')->willReturn(true);
        $app->instance(ApproverDirectory::class, $directory);
        $first = $app->make(WorkflowRuntimePort::class)->startInstance($definition, 'task', UuidV7::generate(), 'sod');
        self::assertSame('failed', $first['status']);

        $a = UuidV7::generate();
        $b = UuidV7::generate();
        $directory = $this->createStub(ApproverDirectory::class);
        $directory->method('candidates')->willReturn([$a]);
        $directory->method('isActive')->willReturn(true);
        $absence = $this->createStub(AbsenceLookup::class);
        $absence->method('available')->willReturn(true);
        $absence->method('active')->willReturnCallback(static fn (string $company, string $user): array =>
            ['id' => $user, 'deputy_id' => $user === $a ? $b : $a]);
        $app->instance(ApproverDirectory::class, $directory);
        $app->instance(AbsenceLookup::class, $absence);
        $second = $app->make(WorkflowRuntimePort::class)->startInstance($definition, 'task', UuidV7::generate(), 'ooo');
        self::assertSame('failed', $second['status']);
        $this->tenantTx($this->runtime, function (PostgresConnection $db): void {
            self::assertSame(['NO_ELIGIBLE_APPROVER', 'OOO_CHAIN_CYCLE'], $db->table('tasks.proc_incidents')
                ->where('company_id', $this->company)->orderBy('error_code')->pluck('error_code')->all());
        });
    }

    public function testDepartmentHeadResolutionWalksTheLtreePastTheInitiator(): void
    {
        $ancestor = UuidV7::generate();
        $parent = UuidV7::generate();
        $leaf = UuidV7::generate();
        $companyLabel = 'c_'.str_replace('-', '', $this->company);
        $parentLabel = 'd_'.str_replace('-', '', $parent);
        $leafLabel = 'd_'.str_replace('-', '', $leaf);
        try {
            $this->admin->transaction(function (PostgresConnection $db) use ($ancestor, $parent, $leaf, $companyLabel, $parentLabel, $leafLabel): void {
                $db->insert(
                    "INSERT INTO org.org_companies (id, label, name, kind, path) VALUES (?, ?, 'Workflow fixture', 'holding_root', CAST(? AS ext.ltree))",
                    [$this->company, $companyLabel, $companyLabel],
                );
                foreach ([$this->actor, $ancestor] as $user) {
                    $db->table('org.org_users')->insert(['id' => $user, 'email' => $user.'@example.test', 'full_name' => 'Workflow fixture']);
                    $db->table('org.org_company_members')->insert(['company_id' => $this->company, 'user_id' => $user]);
                }
                $db->insert(
                    "INSERT INTO org.org_departments (company_id, id, label, name, path, head_user_id) VALUES (?, ?, ?, 'Parent', CAST(? AS ext.ltree), ?)",
                    [$this->company, $parent, $parentLabel, $parentLabel, $ancestor],
                );
                $db->insert(
                    "INSERT INTO org.org_departments (company_id, id, label, name, path, parent_id, head_user_id) VALUES (?, ?, ?, 'Leaf', CAST(? AS ext.ltree), ?, ?)",
                    [$this->company, $leaf, $leafLabel, $parentLabel.'.'.$leafLabel, $parent, $this->actor],
                );
                $db->table('org.org_department_members')->insert([
                    'company_id' => $this->company, 'department_id' => $leaf, 'user_id' => $this->actor, 'is_primary' => true,
                ]);
            });
            $definition = $this->definition();
            $editor = $this->container($this->actor);
            $editor->make(SaveWorkflowDraftAction::class)->studio($definition, 0,
                $this->graph(['type' => 'approval', 'approvers' => [['type' => 'department_head']]]));
            $this->container(UuidV7::generate())->make(PublishWorkflowAction::class)->execute($definition, 1);
            $instance = $editor->make(WorkflowRuntimePort::class)->startInstance($definition, 'task', UuidV7::generate(), 'ltree');
            self::assertSame('waiting_approval', $instance['status']);
            self::assertSame($ancestor, $this->tenantTx($this->runtime, fn (PostgresConnection $db): string =>
                $db->table('tasks.proc_approval_assignments')->where('company_id', $this->company)->value('effective_user_id')));
        } finally {
            $this->admin->transaction(function (PostgresConnection $db) use ($leaf, $parent, $ancestor): void {
                $db->table('org.org_department_members')->where('company_id', $this->company)->delete();
                $db->table('org.org_departments')->where('id', $leaf)->delete();
                $db->table('org.org_departments')->where('id', $parent)->delete();
                $db->table('org.org_company_members')->where('company_id', $this->company)->delete();
                $db->table('org.org_users')->whereIn('id', [$this->actor, $ancestor])->delete();
                $db->table('org.org_companies')->where('id', $this->company)->delete();
            });
        }
    }

    public function testPcntlVoteVersusEscalationHasOneWinner(): void
    {
        if (!function_exists('pcntl_fork')) {
            self::fail('The PostgreSQL race suite requires PCNTL.');
        }
        $voter = UuidV7::generate();
        [$instance, $step, $slots] = $this->approval('parallel_any', [$voter]);
        $slot = $slots[0];
        $schedule = $this->container($voter)->make(WorkflowWakeups::class);
        $this->tenantTx($this->runtime, fn (PostgresConnection $db) => $schedule->schedule(
            $db, $this->company, WakeupTypeRegistry::ApprovalEscalate, $slot->id.':1', 'proc.approval_assignment',
            $slot->id, new DateTimeImmutable('-1 minute'), ['epoch' => 1],
        ));
        $this->runtime->disconnect();
        $this->worker->disconnect();
        $this->admin->disconnect();
        $gate = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
        self::assertIsArray($gate);
        $pid = pcntl_fork();
        self::assertGreaterThanOrEqual(0, $pid);
        if ($pid === 0) {
            fclose($gate[0]);
            try {
                if (fread($gate[1], 1) !== 'y') {
                    exit(14);
                }
                $app = $this->withDirectory($this->container($voter, $this->freshRuntime()));
                $app->make(WorkflowSignalPort::class)->signalApprovalDecision($step, $slot->id, true, 'race-vote');
                exit(10);
            } catch (WorkflowProblem $error) {
                exit($error->status === 409 && $error->errorCode === 'approval_slot_escalated' ? 11 : 12);
            } catch (Throwable) {
                exit(13);
            }
        }

        fclose($gate[1]);
        $this->runtime = $this->freshRuntime();
        $this->worker = $this->newWorkerConnection();
        $worker = $this->withDirectory($this->container($this->actor, $this->worker), UuidV7::generate());
        $claimer = new WakeupClaimer();
        try {
            $leases = $this->tenantTx($this->worker, fn (PostgresConnection $db): array =>
                $claimer->claim($db, 'race-worker', [WakeupTypeRegistry::ApprovalEscalate], 20, 60));
            $lease = array_values(array_filter($leases, static fn ($row): bool => $row->wakeup->entityId === $slot->id))[0] ?? null;
            self::assertNotNull($lease);
            $handler = $worker->makeWith(WorkflowWakeupHandler::class, ['registeredType' => WakeupTypeRegistry::ApprovalEscalate]);
            fwrite($gate[0], 'y');
            $this->tenantTx($this->worker, fn (PostgresConnection $db) =>
                (new ExecuteWakeupAction($claimer))->execute($db, $this->scope(), $lease, $handler));
        } finally {
            fclose($gate[0]);
            pcntl_waitpid($pid, $status);
        }
        self::assertTrue(pcntl_wifexited($status));
        $winner = pcntl_wexitstatus($status);
        self::assertContains($winner, [10, 11]);
        $won = $winner === 11;
        $wakeup = $this->tenantTx($this->runtime, fn (PostgresConnection $db): string =>
            $db->table('tasks.sys_wakeups')->where('id', $lease->id)->value('status'));
        self::assertSame($won ? 'done' : 'obsolete', $wakeup);
        self::assertSame($won ? 0 : 1, $this->tenantTx($this->runtime, fn (PostgresConnection $db): int =>
            $db->table('tasks.proc_steps')->where('instance_id', $instance)->where('node_id', 'end')->count()));
    }

    public function testEscalationReroutesWhenAttendanceIsAvailable(): void
    {
        $voter = UuidV7::generate();
        $alternate = UuidV7::generate();
        [$instance, , $slots] = $this->approval('parallel_any', [$voter]);
        $slot = $slots[0];
        $app = $this->withDirectory($this->container($this->actor, $this->worker), $alternate);
        $schedule = $app->make(WorkflowWakeups::class);
        $this->tenantTx($this->runtime, fn (PostgresConnection $db) => $schedule->schedule(
            $db, $this->company, WakeupTypeRegistry::ApprovalEscalate, $slot->id.':'.$slot->version, 'proc.approval_assignment',
            $slot->id, new DateTimeImmutable('-1 minute'), ['epoch' => (int) $slot->version],
        ));

        $this->runWakeupWithAttendance($app, WakeupTypeRegistry::ApprovalEscalate, $slot->id);

        $this->tenantTx($this->runtime, static function (PostgresConnection $db) use ($instance, $slot, $alternate): void {
            $assignment = $db->table('tasks.proc_approval_assignments')->where('id', $slot->id)->first();
            self::assertSame('pending', $assignment->status);
            self::assertSame('escalated', $assignment->acting_mode);
            self::assertSame($alternate, $assignment->effective_user_id);
            self::assertSame((int) $slot->version + 1, (int) $assignment->version);
            self::assertSame(0, $db->table('tasks.proc_incidents')->where('instance_id', $instance)->count());
        });
    }

    public function testStepResumeAssignsApprovalWhenAttendanceIsAvailable(): void
    {
        $definition = $this->definition();
        $voter = UuidV7::generate();
        $app = $this->withDirectory($this->container($this->actor));
        $nodes = [['id' => 'start', 'type' => 'start']];
        $edges = [];
        $previous = 'start';
        // Start plus nine decisions exhaust the inline tick before the approval.
        for ($i = 1; $i <= 9; $i++) {
            $id = 'decision'.$i;
            $nodes[] = ['id' => $id, 'type' => 'decision'];
            $edges[] = ['from' => $previous, 'to' => $id];
            $edges[] = ['from' => $id, 'to' => 'reject', 'when' => ['value' => false]];
            $previous = $id;
        }
        $nodes[] = ['id' => 'approval', 'type' => 'approval', 'approvers' => [['type' => 'user', 'user_id' => $voter]]];
        $nodes[] = ['id' => 'end', 'type' => 'end'];
        $nodes[] = ['id' => 'reject', 'type' => 'reject'];
        $edges[] = ['from' => $previous, 'to' => 'approval'];
        $edges[] = ['from' => 'approval', 'to' => 'end'];
        $app->make(SaveWorkflowDraftAction::class)->studio($definition, 0, ['nodes' => $nodes, 'edges' => $edges]);
        $this->container(UuidV7::generate())->make(PublishWorkflowAction::class)->execute($definition, 1);
        $instance = $app->make(WorkflowRuntimePort::class)->startInstance($definition, 'task', UuidV7::generate(), 'resume-approval');
        self::assertSame('running', $instance['status']);

        $worker = $this->withDirectory($this->container($this->actor, $this->worker));
        $this->runWakeupWithAttendance($worker, WakeupTypeRegistry::StepResume, $instance['id']);

        $this->tenantTx($this->runtime, static function (PostgresConnection $db) use ($instance, $voter): void {
            self::assertSame('waiting_approval', $db->table('tasks.proc_instances')->where('id', $instance['id'])->value('status'));
            $approval = $db->table('tasks.proc_approval_steps')->where('instance_id', $instance['id'])->first();
            self::assertNotNull($approval);
            self::assertSame($voter, $db->table('tasks.proc_approval_assignments')->where('approval_step_id', $approval->id)
                ->where('status', 'pending')->value('effective_user_id'));
            self::assertSame(0, $db->table('tasks.proc_incidents')->where('instance_id', $instance['id'])->count());
        });
    }

    private function runWakeupWithAttendance(Container $app, WakeupTypeRegistry $type, string $entityId): void
    {
        $absence = $this->createMock(AbsenceLookup::class);
        $absence->method('available')->willReturn(true);
        $absence->expects(self::never())->method('active');
        $app->instance(AbsenceLookup::class, $absence);

        $claimer = new WakeupClaimer();
        $leases = $this->tenantTx($this->worker, fn (PostgresConnection $db): array =>
            $claimer->claim($db, 'attendance-worker', [$type], 20, 60));
        $lease = array_find($leases, static fn (WakeupContext $lease): bool => $lease->wakeup->entityId === $entityId);
        self::assertNotNull($lease);
        $handler = $app->makeWith(WorkflowWakeupHandler::class, ['registeredType' => $type]);
        $this->tenantTx($this->worker, fn (PostgresConnection $db) =>
            (new ExecuteWakeupAction($claimer))->execute($db, $this->scope(), $lease, $handler));
        self::assertSame('done', $this->tenantTx($this->runtime, static fn (PostgresConnection $db): string =>
            $db->table('tasks.sys_wakeups')->where('id', $lease->id)->value('status')));
    }

    private function approval(string $topology, array $users): array
    {
        $definition = $this->definition();
        $app = $this->withDirectory($this->container($this->actor));
        $app->make(SaveWorkflowDraftAction::class)->studio($definition, 0, $this->graph([
            'type' => 'approval', 'topology' => $topology, 'quorum_weight' => 2,
            'approvers' => array_map(static fn (string $user): array => ['type' => 'user', 'user_id' => $user], $users),
        ]));
        $this->container(UuidV7::generate())->make(PublishWorkflowAction::class)->execute($definition, 1);
        $instance = $app->make(WorkflowRuntimePort::class)->startInstance($definition, 'task', UuidV7::generate(), 'start');
        self::assertSame('waiting_approval', $instance['status']);

        return $this->tenantTx($this->runtime, function (PostgresConnection $db) use ($instance): array {
            $step = $db->table('tasks.proc_approval_steps')->where('instance_id', $instance['id'])->first();
            $slots = $db->table('tasks.proc_approval_assignments')->where('approval_step_id', $step->id)->orderBy('order_no')->get()->all();

            return [$instance['id'], $step->id, $slots];
        });
    }

    private function withDirectory(Container $app, ?string $alternate = null): Container
    {
        $directory = $this->createStub(ApproverDirectory::class);
        $directory->method('isActive')->willReturn(true);
        $directory->method('candidates')->willReturnCallback(static fn ($db, $company, $initiator, $dept, $spec): array =>
            array_values(array_filter([$spec['user_id'], $alternate], 'is_string')));
        $app->instance(ApproverDirectory::class, $directory);

        return $app;
    }
}
