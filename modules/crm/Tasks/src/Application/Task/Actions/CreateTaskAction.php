<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Tasks\Application\Task\Actions;

use DateTimeImmutable;
use FlexCrm\Modules\Tasks\Application\Actions\ProjectProjectionAction;
use FlexChassis\Kernel\Database\ScopedDatabasePort;
use FlexCrm\Modules\Access\Contracts\AccessPipeline;
use FlexCrm\Modules\Tasks\Application\Kpi\Services\TaskPerformanceProjector;
use FlexCrm\Modules\Tasks\Application\Task\Ports\TaskEventPublisher;
use FlexCrm\Modules\Tasks\Application\Task\Ports\TaskRepository;
use FlexCrm\Modules\Tasks\Application\Task\Services\ScheduleTaskDeadlines;
use FlexCrm\Modules\Tasks\Application\Task\Services\TaskAccess;
use FlexCrm\Modules\Tasks\Application\Task\Services\TaskFieldPaths;
use FlexCrm\Modules\Tasks\Domain\Task\TaskRuleViolation;

final readonly class CreateTaskAction
{
    public function __construct(
        private ScopedDatabasePort $db,
        private AccessPipeline $access,
        private TaskRepository $tasks,
        private TaskPerformanceProjector $performance,
        private TaskEventPublisher $events,
        private ScheduleTaskDeadlines $deadlines,
        private ?ProjectProjectionAction $projection = null,
    ) {}

    /** @param array<string, mixed> $fields @return array{id: string, version: int} */
    public function execute(array $fields): array
    {
        $scope = $this->db->run($this->db->scope(...));
        $actor = $scope->actorId ?? throw TaskRuleViolation::denied('authorization_denied', 'A task actor is required.');
        $fields['assignee_id'] ??= $actor;
        $grant = $this->access->prepare(
            'tsk.task.create', TaskFieldPaths::forRecord($fields), feature: TaskAccess::FEATURE, input: $fields,
            resource: [
                'company_id' => $scope->scopeId,
                'owner_id' => $fields['assignee_id'],
                'author_id' => $actor,
                'assignee_id' => $fields['assignee_id'],
                'department_id' => $fields['department_id'] ?? null,
                'pipeline_id' => $fields['project_id'] ?? null,
                'stage' => $fields['stage_id'] ?? null,
            ],
        );

        return $this->access->execute($grant, function () use ($grant, $fields): array {
            $at = new DateTimeImmutable();
            $save = fn () => $this->tasks->create($grant->companyId, $grant->actorId, $fields, $at);
            $task = !isset($fields['project_id']) ? $save()
                : ($this->projection?->withWrite($grant->companyId, $grant->actorId, $fields['project_id'], $save)
                    ?? throw TaskRuleViolation::denied('authorization_denied', 'Project owner is unavailable.'));
            $this->performance->assigned($task, $at);
            $this->events->publish('tsk.task.created', $task->id, $task->version, ['assignee_id' => $task->assigneeId]);
            $this->events->publish('tsk.task.assigned', $task->id, $task->version, ['assignee_id' => $task->assigneeId]);
            $this->deadlines->schedule($task, $at);

            return ['id' => $task->id, 'version' => $task->version];
        });
    }
}
