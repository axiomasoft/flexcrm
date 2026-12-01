<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Tasks\Tests\Integration;

use DateTimeImmutable;
use FlexChassis\Kernel\Database\DirectStateMutationException;
use FlexChassis\Kernel\Database\StateMachineSqlGuard;
use FlexChassis\Outbox\Intent\UuidV7;
use FlexCrm\Modules\Tasks\Application\Kpi\Services\TaskPerformanceProjector;
use FlexCrm\Modules\Tasks\Application\Task\Actions\TransitionTaskAction;
use FlexCrm\Modules\Tasks\Domain\Task\TaskTransition;
use FlexCrm\Modules\Tasks\Infrastructure\Persistence\Repositories\PgPerformanceRepository;
use FlexCrm\Modules\Tasks\Infrastructure\StateMachine\TaskStateMachine;
use Illuminate\Database\PostgresConnection;
use PHPUnit\Framework\Attributes\Group;

require_once __DIR__.'/TasksCorePostgresTestCase.php';

#[Group('TasksCore')]
final class TaskAssigneeOnlyAndKpiTest extends TasksCorePostgresTestCase
{
    public function testAuthorCoassigneeAndWatcherCannotSubmitOrComplete(): void
    {
        $assignee = UuidV7::generate();
        $coassignee = UuidV7::generate();
        $watcher = UuidV7::generate();
        $task = $this->seedTask($assignee);
        $this->tenantTx($this->runtime, function (PostgresConnection $db) use ($task, $coassignee, $watcher): void {
            $db->table('tasks.tsk_task_coassignees')->insert([
                'company_id' => $this->company, 'task_id' => $task, 'user_id' => $coassignee, 'added_by' => $this->actor,
            ]);
            $db->table('tasks.tsk_task_watchers')->insert(['company_id' => $this->company, 'task_id' => $task, 'user_id' => $watcher]);
        });
        $mine = $this->transition($assignee);
        $mine->execute($task, TaskTransition::Start);
        foreach ([$this->actor, $coassignee, $watcher] as $actor) {
            foreach ([TaskTransition::Submit, TaskTransition::Complete] as $action) {
                $this->assertWireProblem(403, 'tsk_assignee_only', fn () => $this->transition($actor)->execute($task, $action));
            }
        }
        self::assertSame('done', $mine->execute($task, TaskTransition::Complete)['status']);
        $day = TaskPerformanceProjector::utcDay(new DateTimeImmutable());
        [$db] = $this->services($this->actor);
        $totals = $this->tenantTx($this->worker, function (PostgresConnection $worker) use ($day, $db): array {
            $repo = new PgPerformanceRepository($db);
            $repo->reconcile($worker, $this->company, $day);
            $repo->reconcile($worker, $this->company, $day);

            return $worker->table('tasks.tsk_user_performance_daily')->where('company_id', $this->company)
                ->where('stat_date', $day)->pluck('completed', 'user_id')->all();
        });
        self::assertSame([$assignee => 1], array_map('intval', $totals));
    }

    public function testAssigneeSubmitsRequiredAcceptanceAndCannotCompleteDirectly(): void
    {
        $assignee = UuidV7::generate();
        $task = $this->seedTask($assignee, ['requires_acceptance' => true]);
        $mine = $this->transition($assignee);
        $mine->execute($task, TaskTransition::Start);
        $this->assertWireProblem(409, 'tsk_invalid_transition', fn () => $mine->execute($task, TaskTransition::Complete));
        self::assertSame('review', $mine->execute($task, TaskTransition::Submit)['status']);
        self::assertSame('done', $this->transition($this->actor)->execute($task, TaskTransition::Accept)['status']);
    }

    public function testRawTaskStatusMutationIsBlockedInDatabaseAndSqlGuard(): void
    {
        $task = $this->seedTask($this->actor);
        $write = fn () => $this->tenantTx($this->runtime, fn (PostgresConnection $db): int =>
            $db->update("UPDATE tasks.tsk_tasks SET status = 'done' WHERE company_id = ? AND id = ?", [$this->company, $task]));
        $this->assertSqlState('42501', $write);
        (new StateMachineSqlGuard())->protectConnection($this->runtime, ['tasks.tsk_tasks' => ['status']]);
        $this->expectException(DirectStateMutationException::class);
        $write();
    }

    private function transition(string $actor): TransitionTaskAction
    {
        [$db, , $access, $tasks, $performance, $events] = $this->services($actor);

        return new TransitionTaskAction($access, new TaskStateMachine($db, new StateMachineSqlGuard(), $tasks), $performance, $events);
    }
}
