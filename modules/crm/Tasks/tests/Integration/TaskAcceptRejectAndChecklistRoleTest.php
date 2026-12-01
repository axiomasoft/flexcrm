<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Tasks\Tests\Integration;

use FlexChassis\Kernel\Database\StateMachineSqlGuard;
use FlexChassis\Outbox\Intent\UuidV7;
use FlexCrm\Modules\Tasks\Application\Checklist\Actions\ToggleChecklistItemAction;
use FlexCrm\Modules\Tasks\Application\Task\Actions\TransitionTaskAction;
use FlexCrm\Modules\Tasks\Domain\Task\TaskTransition;
use FlexCrm\Modules\Tasks\Infrastructure\Persistence\Repositories\PgChecklistRepository;
use FlexCrm\Modules\Tasks\Infrastructure\StateMachine\TaskStateMachine;
use Illuminate\Database\PostgresConnection;
use PHPUnit\Framework\Attributes\Group;

require_once __DIR__.'/TasksCorePostgresTestCase.php';

#[Group('TasksCore')]
final class TaskAcceptRejectAndChecklistRoleTest extends TasksCorePostgresTestCase
{
    public function testRejectRequiresReasonAndIncrementsReworkOnlyOnce(): void
    {
        $task = $this->seedTask($this->actor);
        [$db, , $access, $tasks, $performance, $events] = $this->services($this->actor);
        $action = new TransitionTaskAction($access, new TaskStateMachine($db, new StateMachineSqlGuard(), $tasks), $performance, $events);
        $action->execute($task, TaskTransition::Start);
        $action->execute($task, TaskTransition::Submit);
        $this->assertWireProblem(422, 'validation_failed', fn () => $action->execute($task, TaskTransition::Reject));
        self::assertSame('in_progress', $action->execute($task, TaskTransition::Reject, 'Update the description')['status']);
        $row = $this->tenantTx($this->runtime, fn (PostgresConnection $db): object =>
            $db->table('tasks.tsk_tasks')->where('id', $task)->first(['rework_count', 'reject_reason']));
        self::assertSame(1, (int) $row->rework_count);
        self::assertSame('Update the description', $row->reject_reason);
    }

    public function testChecklistRejectsWatcherAndAllowsCoassignee(): void
    {
        $task = $this->seedTask($this->actor);
        $coassignee = UuidV7::generate();
        $watcher = UuidV7::generate();
        $item = $this->tenantTx($this->runtime, function (PostgresConnection $db) use ($task, $coassignee, $watcher): string {
            $db->table('tasks.tsk_task_coassignees')->insert([
                'company_id' => $this->company, 'task_id' => $task, 'user_id' => $coassignee, 'added_by' => $this->actor,
            ]);
            $db->table('tasks.tsk_task_watchers')->insert(['company_id' => $this->company, 'task_id' => $task, 'user_id' => $watcher]);

            return $db->table('tasks.tsk_checklist_items')->insertGetId(['company_id' => $this->company, 'task_id' => $task, 'title' => 'Check']);
        });
        $this->assertWireProblem(403, 'authorization_denied', fn () => $this->checklist($watcher)->execute($task, $item));
        self::assertTrue($this->checklist($coassignee)->execute($task, $item, true));
        $completedBy = $this->tenantTx($this->runtime, fn (PostgresConnection $db): string =>
            $db->table('tasks.tsk_checklist_items')->where('id', $item)->value('completed_by_user_id'));
        self::assertSame($coassignee, $completedBy);
    }

    private function checklist(string $actor): ToggleChecklistItemAction
    {
        [$db, , $access] = $this->services($actor);

        return new ToggleChecklistItemAction($access, new PgChecklistRepository($db));
    }
}
