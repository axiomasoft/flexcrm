<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Tasks\Application\Task\Actions;

use FlexCrm\Modules\AccessControl\Contracts\AccessPipelinePort;
use FlexCrm\Modules\AccessControl\Contracts\FieldPolicyEnforcerPort;
use FlexCrm\Modules\AccessControl\Contracts\ResolvedFieldPolicy;
use FlexCrm\Modules\Tasks\Application\SavedView\SavedViewVisibilityPort;
use FlexCrm\Modules\Tasks\Application\Task\Ports\TaskRepository;
use FlexCrm\Modules\Tasks\Application\Task\Services\TaskAccess;
use FlexCrm\Modules\Tasks\Application\Task\Services\TaskFieldPaths;
use FlexCrm\Modules\Tasks\Domain\SavedView\SavedViewTarget;

final readonly class ListTasksAction
{
    /** @var list<string> */
    public const array FIELDS = [
        'id', 'project_id', 'stage_id', 'sprint_id', 'task_type_id', 'parent_task_id', 'title', 'description',
        'assignee_id', 'author_id', 'department_id', 'due_at', 'requires_acceptance', 'custom_data',
        'status', 'version', 'rework_count', 'started_at', 'submitted_at', 'completed_at',
    ];

    public function __construct(
        private AccessPipelinePort $access,
        private FieldPolicyEnforcerPort $projection,
        private SavedViewVisibilityPort $visibility,
        private TaskRepository $tasks,
    ) {}

    /** @return list<array<string, mixed>> */
    public function execute(?string $after): array
    {
        $grant = $this->access->prepare('tsk.task.view', self::FIELDS, feature: TaskAccess::FEATURE, collection: true);
        $scope = $this->visibility->resolve($grant, SavedViewTarget::Task);
        $rows = $this->access->execute($grant, fn (): array => $this->tasks->page($grant, $scope, $after));
        // Discover custom paths on scoped rows before asking the access pipeline to resolve their rules at Tx0.
        $paths = array_values(array_unique(array_merge(self::FIELDS, ...array_map(TaskFieldPaths::forRecord(...), $rows))));
        if ($paths !== self::FIELDS) {
            $grant = $this->access->prepare('tsk.task.view', $paths, feature: TaskAccess::FEATURE, collection: true);
            $scope = $this->visibility->resolve($grant, SavedViewTarget::Task);
            $rows = $this->access->execute($grant, fn (): array => $this->tasks->page($grant, $scope, $after));
        }

        return array_map(function (array $row) use ($grant): array {
            $rules = array_intersect_key($grant->fields->rules, array_flip(TaskFieldPaths::forRecord($row)));

            return $this->projection->projectRead(ResolvedFieldPolicy::fromRules($rules), $row);
        }, $rows);
    }
}
