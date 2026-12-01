<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Tasks\Tests\Integration;

use FlexChassis\Wire\WireError;
use FlexCrm\Modules\Tasks\Application\Dependency\Actions\LinkTaskDependencyAction;
use FlexCrm\Modules\Tasks\Application\Dependency\Services\TaskDependencyService;
use FlexCrm\Modules\Tasks\Application\Task\Services\TaskQuota;
use FlexCrm\Modules\Tasks\Domain\Dependency\DependencyType;
use FlexCrm\Modules\Tasks\Domain\Task\TaskRuleViolation;
use FlexCrm\Modules\Tasks\Infrastructure\Persistence\Repositories\PgDependencyRepository;
use Illuminate\Database\PostgresConnection;
use PHPUnit\Framework\Attributes\Group;
use Throwable;

require_once __DIR__.'/TasksAdvancedPostgresTestCase.php';

#[Group('TasksAdvanced')]
final class TaskDagCycleConcurrencyTest extends TasksAdvancedPostgresTestCase
{
    public function testChainRejectsClosingEdgeAndKeepsTheOriginalDag(): void
    {
        [$a, $b, $c] = $this->tasks(3);
        $link = $this->link($this->runtime);
        $link->execute($a, $b, DependencyType::FinishToStart);
        $link->execute($b, $c, DependencyType::FinishToStart);
        $this->assertWireProblem(422, 'tsk_dependency_cycle_detected', fn () => $link->execute($c, $a, DependencyType::FinishToStart));
        self::assertSame(2, $this->edges());
    }

    public function testOppositeConcurrentEdgesYield201And422(): void
    {
        self::assertTrue(function_exists('pcntl_fork'));
        [$a, $b] = $this->tasks(2);
        $this->runtime->disconnect();
        $this->worker->disconnect();
        $this->admin->disconnect();
        $children = [];
        try {
            foreach ([[$a, $b], [$b, $a]] as [$from, $to]) {
                $socket = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
                self::assertIsArray($socket);
                $pid = pcntl_fork();
                self::assertGreaterThanOrEqual(0, $pid);
                if ($pid === 0) {
                    fclose($socket[0]);
                    stream_set_timeout($socket[1], 10);
                    if (fread($socket[1], 1) !== 's') {
                        exit(3);
                    }
                    fclose($socket[1]);
                    try {
                        $this->link($this->freshRuntime())->execute($from, $to, DependencyType::FinishToStart);
                        exit(0);
                    } catch (WireError|TaskRuleViolation $error) {
                        exit($error->status === 422 && $error->errorCode === 'tsk_dependency_cycle_detected' ? 1 : 2);
                    } catch (Throwable $failure) {
                        fwrite(STDERR, $failure::class.' '.$failure->getMessage().PHP_EOL);
                        exit(4);
                    }
                }
                fclose($socket[1]);
                $children[$pid] = $socket[0];
            }
        } finally {
            foreach ($children as $socket) {
                fwrite($socket, 's');
                fclose($socket);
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
        self::assertSame(1, $this->edges());
    }

    public function test501stProjectEdgeIsRejected(): void
    {
        $project = $this->seedProject();
        $a = $this->seedTask($this->actor, ['project_id' => $project]);
        $this->tenantTx($this->runtime, fn (PostgresConnection $db): bool => $db->insert(<<<'SQL'
            WITH successors AS (
                INSERT INTO tasks.tsk_tasks (company_id, project_id, author_id, assignee_id, title)
                SELECT ?, ?, ?, ?, 'Successor' FROM generate_series(1, 500)
                RETURNING id
            )
            INSERT INTO tasks.tsk_dependencies (company_id, project_id, predecessor_task_id, successor_task_id, dependency_type)
            SELECT ?, ?, ?, id, 'FS' FROM successors
            SQL, [$this->company, $project, $this->actor, $this->actor, $this->company, $project, $a]));
        $b = $this->seedTask($this->actor, ['project_id' => $project]);
        $this->assertWireProblem(402, 'quota_exceeded', fn () => $this->link($this->runtime)->execute($a, $b, DependencyType::FinishToStart));
        self::assertSame(500, $this->edges());
    }

    public function testCrossProjectEdgeIsRejected(): void
    {
        [$a] = $this->tasks(1);
        $b = $this->seedTask($this->actor, ['project_id' => $this->seedProject('OTHER')]);
        $this->assertWireProblem(422, 'tsk_dependency_project_mismatch', fn () =>
            $this->link($this->runtime)->execute($a, $b, DependencyType::FinishToStart));
        self::assertSame(0, $this->edges());
    }

    /** @return list<string> */
    private function tasks(int $count): array
    {
        $project = $this->seedProject();

        return array_map(fn (): string => $this->seedTask($this->actor, ['project_id' => $project]), range(1, $count));
    }

    private function link(PostgresConnection $connection): LinkTaskDependencyAction
    {
        [$db, $access, $taskAccess, , , $events] = $this->services($this->actor, $connection);
        $dependencies = new PgDependencyRepository($db);
        $graph = new TaskDependencyService($access, $taskAccess, $dependencies);

        return new LinkTaskDependencyAction($graph, $dependencies, new TaskQuota($this->tariff(LinkTaskDependencyAction::QUOTA, '500')), $events);
    }

    private function edges(): int
    {
        return $this->tenantTx($this->runtime, fn (PostgresConnection $db): int =>
            $db->table('tasks.tsk_dependencies')->where('company_id', $this->company)->count());
    }
}
