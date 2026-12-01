<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Tasks\Tests\Integration;

use DateTimeImmutable;
use FlexChassis\Kernel\Database\StateMachineSqlGuard;
use FlexCrm\Modules\AccessControl\Contracts\FieldPolicyEnforcerPort;
use FlexCrm\Modules\Tasks\Application\Recurrence\Actions\MaterializeRecurrenceAction;
use FlexCrm\Modules\Tasks\Application\Recurrence\Services\RecurrenceRuleService;
use FlexCrm\Modules\Tasks\Application\Recurrence\Services\RecurrenceWakeupScheduler;
use FlexCrm\Modules\Tasks\Application\Task\Actions\TransitionTaskAction;
use FlexCrm\Modules\Tasks\Domain\Recurrence\LocalWallTime;
use FlexCrm\Modules\Tasks\Domain\Task\TaskTransition;
use FlexCrm\Modules\Tasks\Domain\Wakeup\WakeupOutcome;
use FlexCrm\Modules\Tasks\Infrastructure\Persistence\Repositories\PgPerformanceRepository;
use FlexCrm\Modules\Tasks\Infrastructure\Persistence\Repositories\PgRecurrenceRepository;
use FlexCrm\Modules\Tasks\Infrastructure\Recurrence\OutboxRecurrenceInstancePublisher;
use FlexCrm\Modules\Tasks\Infrastructure\Recurrence\RRuleDateExpander;
use FlexCrm\Modules\Tasks\Infrastructure\StateMachine\TaskStateMachine;
use Illuminate\Database\PostgresConnection;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;

require_once __DIR__.'/TasksAdvancedPostgresTestCase.php';

#[Group('TasksAdvanced')]
final class RecurrenceInstanceFirstDstTest extends TasksAdvancedPostgresTestCase
{
    #[DataProvider('dstCases')]
    public function testWorkerMaterializesDstDateAndConflictReturnsExistingRow(string $date, string $utc): void
    {
        $now = new DateTimeImmutable($date.'T00:00:00Z');
        $until = $now->modify('+1 day');
        $id = $this->seedRule(['anchor_local_date' => $date, 'until_local_date' => $until->format('Y-m-d')]);
        $repo = new PgRecurrenceRepository();
        [$scoped, , , , , $events] = $this->services($this->actor);
        $tick = new MaterializeRecurrenceAction(
            $repo, new RRuleDateExpander(), new LocalWallTime(), new RecurrenceWakeupScheduler($repo),
            new OutboxRecurrenceInstancePublisher($events, new PgPerformanceRepository($scoped)),
        );
        $this->tenantTx($this->worker, function (PostgresConnection $db) use ($id, $date, $utc, $now, $repo, $tick): void {
            self::assertSame(WakeupOutcome::Done, $tick->execute($db, $this->scope(), $id, 1, $now));
            self::assertSame(WakeupOutcome::Done, $tick->execute($db, $this->scope(), $id, 1, $now));
            $tasks = $db->table('tasks.tsk_tasks')->where('company_id', $this->company)->where('recurrence_rule_id', $id)->get();
            self::assertCount(2, $tasks);
            $task = $tasks->firstWhere('occurrence_key', $date);
            self::assertNotNull($task);
            $due = new DateTimeImmutable($task->due_at);
            self::assertSame($utc, gmdate('Y-m-d\TH:i:s\Z', $due->getTimestamp()));
            $rule = $repo->find($db, $this->company, $id, lock: true);
            self::assertNotNull($rule);
            self::assertSame(['id' => $task->id, 'was_inserted' => false], $repo->insertOccurrence($db, $rule, $date, $due));
        });
    }

    public static function dstCases(): iterable
    {
        yield 'spring gap' => ['2026-03-29', '2026-03-29T01:00:00Z'];
        yield 'autumn fold' => ['2026-10-25', '2026-10-25T00:30:00Z'];
    }

    public function testFutureTemplateEditOnlyTouchesFutureUnstartedAttachedInstances(): void
    {
        $id = $this->seedRule();
        $instances = [];
        foreach (['past', 'open', 'started', 'completed', 'detached'] as $name) {
            $instances[$name] = $this->seedTask($this->actor, [
                'recurrence_rule_id' => $id,
                'occurrence_key' => $name,
                'due_at' => (new DateTimeImmutable($name === 'past' ? '-1 day' : '+1 day'))->format(DATE_ATOM),
                'recurrence_detached' => $name === 'detached',
            ]);
        }
        [$db, $access, $taskAccess, $tasks, , $events] = $this->services($this->actor);
        $transition = new TransitionTaskAction($taskAccess, new TaskStateMachine($db, new StateMachineSqlGuard(), $tasks), $events);
        $transition->execute($instances['started'], TaskTransition::Start);
        $transition->execute($instances['completed'], TaskTransition::Start);
        $transition->execute($instances['completed'], TaskTransition::Complete);
        $before = $this->rows($id);
        $repo = new PgRecurrenceRepository();
        $rules = new RecurrenceRuleService($db, $access, $this->createStub(FieldPolicyEnforcerPort::class),
            $this->tariff('tasks.recurrence_window_days', '30'), $repo, new RRuleDateExpander(), new RecurrenceWakeupScheduler($repo));
        self::assertSame(2, $rules->update($id, 1, ['title' => 'Future title']));
        $after = $this->rows($id);
        foreach (['past', 'started', 'completed', 'detached'] as $name) {
            self::assertSame($before[$name], $after[$name]);
        }
        self::assertSame('Future title', $after['open']['title']);
        self::assertSame(2, (int) $after['open']['version']);
    }

    /** @return array<string, array<string, mixed>> */
    private function rows(string $id): array
    {
        return $this->tenantTx($this->runtime, fn (PostgresConnection $db): array =>
            $db->table('tasks.tsk_tasks')->where('company_id', $this->company)->where('recurrence_rule_id', $id)
                ->get()->mapWithKeys(static fn (object $row): array => [$row->occurrence_key => (array) $row])->all());
    }
}
