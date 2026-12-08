<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Tasks\Application\Template\Actions;

use Closure;
use DateTimeImmutable;
use FlexChassis\Kernel\Database\ScopedDatabasePort;
use FlexCrm\Modules\Access\Contracts\AccessPipeline;
use FlexCrm\Modules\Access\Contracts\FieldPolicyEnforcer;
use FlexCrm\Modules\Tasks\Application\Dependency\Actions\LinkTaskDependencyAction;
use FlexCrm\Modules\Tasks\Application\Dependency\Ports\DependencyRepository;
use FlexCrm\Modules\Tasks\Application\Dependency\Services\TaskDependencyService;
use FlexCrm\Modules\Tasks\Application\Kpi\Services\TaskPerformanceProjector;
use FlexCrm\Modules\Tasks\Application\Project\Ports\PlanningRepository;
use FlexCrm\Modules\Tasks\Application\Task\Ports\TaskEventPublisher;
use FlexCrm\Modules\Tasks\Application\Task\Ports\TaskRepository;
use FlexCrm\Modules\Tasks\Application\Task\Services\ScheduleTaskDeadlines;
use FlexCrm\Modules\Tasks\Application\Task\Services\TaskAccess;
use FlexCrm\Modules\Tasks\Application\Task\Services\TaskQuota;
use FlexCrm\Modules\Tasks\Application\Template\Ports\TaskTemplateRepository;
use FlexCrm\Modules\Tasks\Application\Template\Services\TaskTemplateService;
use FlexCrm\Modules\Tasks\Application\Template\Services\TemplateSchedule;
use FlexCrm\Modules\Tasks\Domain\Dependency\DependencyType;
use FlexCrm\Modules\Tasks\Domain\Project\PlanningResource;
use FlexCrm\Modules\Tasks\Domain\Task\TaskRuleViolation;
use LogicException;

final readonly class InstantiateTaskTemplateAction
{
    public function __construct(
        private ScopedDatabasePort $db,
        private AccessPipeline $access,
        private FieldPolicyEnforcer $fields,
        private TaskTemplateService $templates,
        private TaskTemplateRepository $records,
        private PlanningRepository $projects,
        private TaskRepository $tasks,
        private DependencyRepository $dependencies,
        private TaskQuota $quota,
        private TemplateSchedule $schedule,
        private TaskPerformanceProjector $performance,
        private TaskEventPublisher $events,
        private ScheduleTaskDeadlines $deadlines,
    ) {}

    /** @return array{root_task_id: string, task_ids: array<string, string>} */
    public function execute(string $templateId, string $project, DateTimeImmutable $anchor, ?Closure $once = null): array
    {
        [$company, $template, $tree] = $this->templates->snapshot($templateId);
        $tree ??= throw new LogicException('A template tree is required.');
        $source = $this->access->prepare(
            TaskTemplateService::PERMISSION, [], feature: TaskAccess::FEATURE, input: [],
            resource: TaskTemplateService::facts($company, $template['author_id']),
        );
        $projectRow = $this->db->run(fn (): array => $this->projects->find(PlanningResource::Project, $company, $project));
        $facts = [
            'company_id' => $company, 'owner_id' => $source->actorId, 'author_id' => $source->actorId,
            'assignee_id' => $source->actorId, 'department_id' => $projectRow['department_id'],
            'group_id' => $projectRow['group_id'], 'pipeline_id' => $project,
        ];
        $edgeCount = $tree->edgeCount();
        $dest = $this->access->prepare(
            'tsk.task.create', ['title', 'project_id', 'assignee_id', 'planned_start_at', 'due_at', 'parent_task_id'],
            feature: TaskAccess::FEATURE, input: [], resource: $facts,
        );
        $edgeGrant = $edgeCount === 0 ? null : $this->access->prepare(
            TaskDependencyService::PERMISSION, ['successor_task_id', 'dependency_type', 'lag_minutes'],
            feature: TaskDependencyService::FEATURE, input: [], resource: $facts,
        );
        $limit = $edgeGrant === null ? null : $this->quota->limit($edgeGrant, LinkTaskDependencyAction::QUOTA) ?? '2000';

        $instantiate = function () use ($company, $template, $tree, $project, $projectRow, $anchor, $dest, $edgeGrant, $edgeCount, $limit): array {
            if ($edgeGrant !== null) {
                $this->dependencies->lockCompanyGraph($company);
                TaskQuota::assertRoom($this->dependencies->countInProject($company, $project) + $edgeCount - 1, $limit);
            }
            $this->templates->assertCurrent($company, $template, lock: true);
            if ($tree->usesWorkdayOffsets) {
                throw TaskRuleViolation::conflict('tsk_template_incompatible_format', 'Instantiate this template through the workday-offset operation.');
            }
            if ($this->projects->find(PlanningResource::Project, $company, $project, lock: true) !== $projectRow) {
                throw TaskRuleViolation::conflict('stale_version', 'The project changed. Refresh and retry.');
            }

            $now = new DateTimeImmutable();
            $tasks = [];
            foreach ($tree->nodes as $node) {
                [$start, $due] = $this->schedule->dates($node, $anchor);
                $fields = [
                    'title' => $node->title, 'project_id' => $project, 'assignee_id' => $dest->actorId,
                    'due_at' => $due->format(DATE_ATOM),
                ];
                if ($node->parentKey !== null) {
                    $fields['parent_task_id'] = $tasks[$node->parentKey]->id;
                }
                $this->fields->assertWrite($dest->fields, $fields + ['planned_start_at' => $start->format(DATE_ATOM)]);
                $task = $this->tasks->create($company, $dest->actorId, $fields, $now);
                $this->records->setTaskStart($company, $task->id, $start->format(DATE_ATOM));
                $this->performance->assigned($task, $now);
                $this->events->publish('tsk.task.created', $task->id, $task->version, ['assignee_id' => $task->assigneeId]);
                $this->events->publish('tsk.task.assigned', $task->id, $task->version, ['assignee_id' => $task->assigneeId]);
                $this->deadlines->schedule($task, $now);
                $tasks[$node->key] = $task;
            }
            foreach ($tree->nodes as $node) {
                foreach ($node->dependencies as $edge) {
                    $from = $tasks[$edge['predecessor_node_key']];
                    $to = $tasks[$node->key];
                    $type = DependencyType::from($edge['dependency_type']);
                    $grant = $edgeGrant ?? throw new LogicException('Template dependency authorization is required.');
                    $this->fields->assertWrite($grant->fields, [
                        'successor_task_id' => $to->id, 'dependency_type' => $type->value, 'lag_minutes' => $edge['lag_minutes'],
                    ]);
                    $id = $this->dependencies->insert($company, $project, $from->id, $to->id, $type, $edge['lag_minutes']);
                    $this->events->publish('tsk.dependency.linked', $from->id, $from->version, [
                        'dependency_id' => $id, 'project_id' => $project, 'predecessor_task_id' => $from->id,
                        'successor_task_id' => $to->id, 'dependency_type' => $type->value, 'lag_minutes' => $edge['lag_minutes'],
                    ]);
                }
            }

            return [
                'root_task_id' => $tasks[$tree->nodes[0]->key]->id,
                'task_ids' => array_map(static fn ($task): string => $task->id, $tasks),
            ];
        };

        return $this->access->execute($source, function () use ($dest, $edgeGrant, $instantiate, $once): array {
            $this->access->execute($dest, static fn () => null);
            if ($edgeGrant !== null) {
                $this->access->execute($edgeGrant, static fn () => null);
            }

            return $once === null ? $instantiate() : $once($instantiate);
        });
    }
}
