<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Tasks\Tests\Integration;

use FlexChassis\Kernel\Identifiers\UuidV7;
use FlexChassis\Wire\WireError;
use FlexCrm\Modules\Tasks\Application\Checklist\Actions\AddChecklistItemAction;
use FlexCrm\Modules\Tasks\Application\Task\Actions\AddCoassigneeAction;
use FlexCrm\Modules\Tasks\Application\Task\Services\TaskQuota;
use FlexCrm\Modules\Tasks\Application\TimeLog\Actions\StopTimerAction;
use FlexCrm\Modules\Tasks\Application\TimeLog\Services\TimerService;
use FlexCrm\Modules\Tasks\Domain\Task\TaskRuleViolation;
use FlexCrm\Modules\Tasks\Infrastructure\Persistence\Repositories\PgChecklistRepository;
use FlexCrm\Modules\Tasks\Infrastructure\Persistence\Repositories\PgTaskParticipantRepository;
use FlexCrm\Modules\Tasks\Infrastructure\Persistence\Repositories\PgTimerRepository;
use Illuminate\Database\PostgresConnection;
use PHPUnit\Framework\Attributes\Group;
use Throwable;

require_once __DIR__.'/TasksCorePostgresTestCase.php';

#[Group('TasksCore')]
final class TaskPerParentCapsAndTimerConcurrencyTest extends TasksCorePostgresTestCase
{
    public function testSoloCoassigneeAndChecklistCapsArePerTask(): void
    {
        $task = $this->seedTask($this->actor);
        $otherTask = $this->seedTask($this->actor);
        $this->tenantTx($this->runtime, function (PostgresConnection $db) use ($task): void {
            $db->insert('INSERT INTO tasks.tsk_task_coassignees (company_id, task_id, user_id, added_by)
                SELECT ?, ?, uuidv7(), ? FROM generate_series(1, 20)', [$this->company, $task, $this->actor]);
            $db->insert("INSERT INTO tasks.tsk_checklist_items (company_id, task_id, title)
                SELECT ?, ?, 'Check ' || n FROM generate_series(1, 200) n", [$this->company, $task]);
        });
        [$db, , $access, , , $events] = $this->services($this->actor);
        $quota = new TaskQuota($this->soloTariffs());
        $participants = new AddCoassigneeAction($access, $quota, new PgTaskParticipantRepository($db), $events);
        $checklist = new AddChecklistItemAction($access, $quota, new PgChecklistRepository($db));
        $newUser = UuidV7::generate();
        $this->assertWireProblem(402, 'quota_exceeded', fn () => $participants->execute($task, $newUser));
        $this->assertWireProblem(402, 'quota_exceeded', fn () => $checklist->execute($task, 'Overflow'));
        self::assertTrue($participants->execute($otherTask, $newUser));
        self::assertNotEmpty($checklist->execute($otherTask, 'Fits'));
    }

    public function testConcurrentTimerStartsYield201And409(): void
    {
        self::assertTrue(function_exists('pcntl_fork'));
        $task = $this->seedTask($this->actor);
        $this->runtime->disconnect();
        $this->worker->disconnect();
        $this->admin->disconnect();
        $children = [];
        try {
            foreach ([1, 2] as $_) {
                $gate = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
                self::assertIsArray($gate);
                $pid = pcntl_fork();
                self::assertGreaterThanOrEqual(0, $pid);
                if ($pid === 0) {
                    fclose($gate[0]);
                    stream_set_timeout($gate[1], 10);
                    if (fread($gate[1], 1) !== 's') {
                        exit(3);
                    }
                    fclose($gate[1]);
                    try {
                        $this->timerStart($this->freshRuntime())->execute($task);
                        exit(0);
                    } catch (WireError|TaskRuleViolation $error) {
                        exit($error->status === 409 && $error->errorCode === 'timer_already_running' ? 1 : 2);
                    } catch (Throwable $failure) {
                        fwrite(STDERR, $failure::class.' '.$failure->getMessage().PHP_EOL);
                        exit(4);
                    }
                }
                fclose($gate[1]);
                $children[$pid] = $gate[0];
            }
        } finally {
            foreach ($children as $gate) {
                fwrite($gate, 's');
                fclose($gate);
            }
            $this->runtime = $this->freshRuntime();
        }
        $outcomes = [];
        foreach (array_keys($children) as $pid) {
            pcntl_waitpid($pid, $status);
            $outcomes[] = pcntl_wifexited($status) ? pcntl_wexitstatus($status) : null;
        }
        sort($outcomes);
        self::assertSame([0, 1], $outcomes);
        self::assertSame(1, $this->tenantTx($this->runtime, fn (PostgresConnection $db): int =>
            $db->table('tasks.tsk_timers')->where('company_id', $this->company)->whereNull('stopped_at')->count()));
    }

    public function testAutoStopAndStopWriteOneLogPerTimerToTheActualLogger(): void
    {
        $first = $this->seedTask(UuidV7::generate());
        $second = $this->seedTask(UuidV7::generate());
        $start = $this->timerStart($this->runtime);
        $start->execute($first);
        $start->execute($second, true);
        [$db, $access, $tasks, $repo, $performance, $events] = $this->services($this->actor);
        $stop = new StopTimerAction($tasks, $access, new TimerService(new PgTimerRepository($db), $repo, $tasks, $performance, $events));
        $log = $stop->execute($second);
        self::assertGreaterThanOrEqual(1, $log['duration_seconds']);
        $this->assertWireProblem(409, 'tsk_timer_not_running', fn () => $stop->execute($second));
        $this->tenantTx($this->runtime, function (PostgresConnection $db): void {
            self::assertSame(2, $db->table('tasks.tsk_time_logs')->where('company_id', $this->company)->where('user_id', $this->actor)->count());
            self::assertGreaterThanOrEqual(2, (int) $db->table('tasks.tsk_user_performance_daily')
                ->where('company_id', $this->company)->where('user_id', $this->actor)->sum('logged_seconds'));
        });
    }

    public function testOnlyOneActiveSprintPerProject(): void
    {
        $project = $this->tenantTx($this->runtime, fn (PostgresConnection $db): string => $db->table('tasks.tsk_projects')
            ->insertGetId(['company_id' => $this->company, 'code' => 'TEST', 'name' => 'Test']));
        $insert = fn (string $name, string $status) => $this->tenantTx($this->runtime, fn (PostgresConnection $db): bool =>
            $db->table('tasks.tsk_sprints')->insert([
                'company_id' => $this->company, 'project_id' => $project, 'name' => $name, 'status' => $status,
                'starts_at' => '2026-04-05T00:00:00+00:00', 'ends_at' => '2026-04-19T00:00:00+00:00',
            ]));
        self::assertTrue($insert('First', 'active'));
        self::assertTrue($insert('Planned', 'planned'));
        $this->assertSqlState('23505', fn () => $insert('Conflicting', 'active'));
    }
}
