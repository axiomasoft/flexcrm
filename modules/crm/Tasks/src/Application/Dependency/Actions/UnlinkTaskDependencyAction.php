<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Tasks\Application\Dependency\Actions;

use FlexCrm\Modules\Tasks\Application\Dependency\Ports\DependencyRepository;
use FlexCrm\Modules\Tasks\Application\Dependency\Services\TaskDependencyService;
use FlexCrm\Modules\Tasks\Application\Task\Ports\TaskEventPublisher;
use FlexCrm\Modules\Tasks\Domain\Task\TaskSnapshot;

final readonly class UnlinkTaskDependencyAction
{
    public function __construct(
        private TaskDependencyService $graph,
        private DependencyRepository $dependencies,
        private TaskEventPublisher $events,
    ) {}

    public function execute(string $predecessorId, string $successorId): void
    {
        [$predecessor, $successor] = $this->graph->endpoints($predecessorId, $successorId);
        $this->graph->mutate($predecessor, $successor, function (TaskSnapshot $from, TaskSnapshot $to, string $project): void {
            $id = $this->dependencies->delete($from->companyId, $project, $from->id, $to->id);
            if ($id !== null) {
                $this->events->publish('tsk.dependency.unlinked', $from->id, $from->version, [
                    'dependency_id' => $id, 'project_id' => $project,
                    'predecessor_task_id' => $from->id, 'successor_task_id' => $to->id,
                ]);
            }
        });
    }
}
