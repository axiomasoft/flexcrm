<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Tasks\Tests\Integration;

use DateTimeImmutable;
use FlexCrm\Modules\AccessControl\Contracts\FieldPolicyEnforcerPort;
use FlexCrm\Modules\AccessControl\Infrastructure\Quotas\LocalEntityCapLimiter;
use FlexCrm\Modules\Tasks\Application\Dependency\Actions\LinkTaskDependencyAction;
use FlexCrm\Modules\Tasks\Application\Task\Services\ScheduleTaskDeadlines;
use FlexCrm\Modules\Tasks\Application\Task\Services\TaskQuota;
use FlexCrm\Modules\Tasks\Application\Template\Actions\InstantiateTaskTemplateAction;
use FlexCrm\Modules\Tasks\Application\Template\Services\TaskTemplateService;
use FlexCrm\Modules\Tasks\Application\Template\Services\TemplateSchedule;
use FlexCrm\Modules\Tasks\Domain\Template\RussianProductionCalendar2026;
use FlexCrm\Modules\Tasks\Domain\Template\TaskTemplateTree;
use FlexCrm\Modules\Tasks\Infrastructure\Persistence\Repositories\PgDependencyRepository;
use FlexCrm\Modules\Tasks\Infrastructure\Persistence\Repositories\PgPlanningRepository;
use FlexCrm\Modules\Tasks\Infrastructure\Persistence\Repositories\PgTaskTemplateRepository;
use FlexCrm\Modules\Tasks\Infrastructure\Wakeup\Repositories\PgWakeupRepository;
use Illuminate\Database\PostgresConnection;
use PHPUnit\Framework\Attributes\Group;

require_once __DIR__.'/TasksAdvancedPostgresTestCase.php';

#[Group('TasksAdvanced')]
final class TaskTemplateBoundsAndQuotaTest extends TasksAdvancedPostgresTestCase
{
    public function testDepthSixIsRejected(): void
    {
        $nodes = [];
        foreach (range(1, 6) as $level) {
            $nodes[] = ['node_key' => 'node'.$level, 'parent_node_key' => $level === 1 ? null : 'node'.($level - 1), 'title' => 'Task'];
        }
        $this->assertWireProblem(422, 'tsk_template_bounds', fn () => new TaskTemplateTree($nodes));
    }

    public function test101NodesAreRejected(): void
    {
        $nodes = [['node_key' => 'root', 'title' => 'Root']];
        foreach (range(1, 100) as $n) {
            $nodes[] = ['node_key' => 'node'.$n, 'parent_node_key' => 'root', 'title' => 'Child'];
        }
        $this->assertWireProblem(422, 'tsk_template_bounds', fn () => new TaskTemplateTree($nodes));
    }

    public function testIntraTemplateCycleIsRejected(): void
    {
        $this->assertWireProblem(422, 'tsk_dependency_cycle_detected', fn () => new TaskTemplateTree([
            ['node_key' => 'root', 'title' => 'Root', 'intra_dependencies_json' => [['predecessor_node_key' => 'child']]],
            ['node_key' => 'child', 'title' => 'Child', 'parent_node_key' => 'root',
                'intra_dependencies_json' => [['predecessor_node_key' => 'root']]],
        ]));
    }

    public function testSoloTemplateCounterRejectsTheEleventhAndReturnsCapacityOnArchive(): void
    {
        [$db, $access] = $this->services($this->actor);
        $records = new PgTaskTemplateRepository($db);
        $caps = new LocalEntityCapLimiter($db, $this->tariff(TaskTemplateService::QUOTA, '10'));
        $templates = new TaskTemplateService($db, $access, $this->createStub(FieldPolicyEnforcerPort::class), $caps, $records);
        $tree = new TaskTemplateTree([['node_key' => 'root', 'title' => 'Root']]);
        $ids = [];
        try {
            for ($n = 0; $n < 10; $n++) {
                $ids[] = $templates->create('Template', $tree);
            }
            $this->assertWireProblem(402, 'quota_exceeded', fn () => $templates->create('Overflow', $tree));
            $templates->archive(array_pop($ids));
            $ids[] = $templates->create('Replacement', $tree);
            self::assertCount(10, $ids);
        } finally {
            foreach ($ids as $id) {
                $templates->archive($id);
            }
        }
    }

    public function testInstantiationWritesTheTreeAndBusinessDatesAtomically(): void
    {
        [$db, $access, , $tasks, $performance, $events] = $this->services($this->actor);
        $records = new PgTaskTemplateRepository($db);
        $fields = $this->createStub(FieldPolicyEnforcerPort::class);
        $caps = new LocalEntityCapLimiter($db, $this->tariff(TaskTemplateService::QUOTA, '100'));
        $templates = new TaskTemplateService($db, $access, $fields, $caps, $records);
        $instantiate = new InstantiateTaskTemplateAction(
            $db, $access, $fields, $templates, $records, new PgPlanningRepository($db), $tasks, new PgDependencyRepository($db),
            new TaskQuota($this->tariff(LinkTaskDependencyAction::QUOTA, '500')),
            new TemplateSchedule(new RussianProductionCalendar2026()), $performance, $events,
            new ScheduleTaskDeadlines($db, new PgWakeupRepository()),
        );
        $project = $this->seedProject();
        $id = $templates->create('Tree', new TaskTemplateTree([
            ['node_key' => 'root', 'title' => 'Root'],
            ['node_key' => 'child', 'title' => 'Child', 'parent_node_key' => 'root', 'calendar_mode' => 'business',
                'relative_due_offset_min' => 1440, 'intra_dependencies_json' => [['predecessor_node_key' => 'root']]],
        ]));
        try {
            $this->assertWireProblem(422, 'tsk_business_calendar_unavailable', fn () =>
                $instantiate->execute($id, $project, new DateTimeImmutable('2026-12-30T10:00:00+03:00')));
            $this->tenantTx($this->runtime, fn (PostgresConnection $sql) =>
                self::assertSame(0, $sql->table('tasks.tsk_tasks')->where('project_id', $project)->count()));
            $result = $instantiate->execute($id, $project, new DateTimeImmutable('2026-01-08T10:00:00+03:00'));
            $this->tenantTx($this->runtime, function (PostgresConnection $sql) use ($result, $project): void {
                $child = $sql->table('tasks.tsk_tasks')->where('id', $result['task_ids']['child'])->first();
                self::assertSame($result['root_task_id'], $child->parent_task_id);
                self::assertSame('2026-01-13T07:00:00+00:00', gmdate(DATE_ATOM, (new DateTimeImmutable($child->due_at))->getTimestamp()));
                self::assertSame(1, $sql->table('tasks.tsk_dependencies')->where('project_id', $project)->count());
            });
        } finally {
            $templates->archive($id);
        }
    }
}
