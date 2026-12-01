<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Tasks\Application\Dependency\Actions;

use FlexCrm\Modules\AccessControl\Contracts\PreparedAuthorization;
use FlexCrm\Modules\Tasks\Application\Dependency\Ports\DependencyRepository;
use FlexCrm\Modules\Tasks\Application\Dependency\Services\TaskDependencyService;
use FlexCrm\Modules\Tasks\Application\Task\Ports\TaskEventPublisher;
use FlexCrm\Modules\Tasks\Application\Task\Services\TaskQuota;
use FlexCrm\Modules\Tasks\Domain\Dependency\DependencyType;
use FlexCrm\Modules\Tasks\Domain\Task\TaskRuleViolation;
use FlexCrm\Modules\Tasks\Domain\Task\TaskSnapshot;

final readonly class LinkTaskDependencyAction
{
    public const string QUOTA = 'tasks.dependency_graph_max_edges';

    public function __construct(
        private TaskDependencyService $graph,
        private DependencyRepository $dependencies,
        private TaskQuota $quota,
        private TaskEventPublisher $events,
    ) {}

    public function execute(string $predecessorId, string $successorId, DependencyType $type, int $lag = 0): string
    {
        if ($lag < -2147483648 || $lag > 2147483647) {
            throw TaskRuleViolation::invalidInput('The lag exceeds the supported minute range.', 'validation_failed');
        }
        [$predecessor, $successor] = $this->graph->endpoints($predecessorId, $successorId);

        return $this->graph->mutate(
            $predecessor,
            $successor,
            function (TaskSnapshot $from, TaskSnapshot $to, string $project, ?string $limit) use ($type, $lag): string {
                $company = $from->companyId;
                TaskQuota::assertRoom($this->dependencies->countInProject($company, $project), $limit ?? '2000');
                if ($this->dependencies->wouldCycle($company, $project, $from->id, $to->id)) {
                    throw TaskDependencyService::cycle();
                }

                $id = $this->dependencies->insert($company, $project, $from->id, $to->id, $type, $lag);
                $this->events->publish('tsk.dependency.linked', $from->id, $from->version, [
                    'dependency_id' => $id,
                    'project_id' => $project,
                    'predecessor_task_id' => $from->id,
                    'successor_task_id' => $to->id,
                    'dependency_type' => $type->value,
                    'lag_minutes' => $lag,
                ]);

                return $id;
            },
            fn (PreparedAuthorization $grant): ?string => $this->quota->limit($grant, self::QUOTA),
            ['successor_task_id' => $successorId, 'dependency_type' => $type->value, 'lag_minutes' => $lag],
        );
    }
}
