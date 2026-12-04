<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Tasks\Application\Services;

use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Problem\ProblemCategory;
use FlexCrm\Modules\Tasks\Domain\Contracts\DependencyGraphRepository;
use FlexCrm\Modules\Tasks\Domain\Entities\TaskDependency;

/**
 * Enforces DAG acyclicity on `FS | SS | FF | SF` task dependencies (`tasks.dependency_cycle_detected`).
 */
final readonly class TaskDagCycleGuardService
{
    public function __construct(
        private ?DependencyGraphRepository $graph = null,
    ) {}

    /**
     * Asserts that adding `predecessorTaskId -> successorTaskId` does not introduce a self-edge or cycle.
     *
     * @param list<TaskDependency>|null $existingEdges Optional preloaded graph edges for pure in-memory checks
     */
    public function assertAcyclic(
        string $companyId,
        string $predecessorTaskId,
        string $successorTaskId,
        ?array $existingEdges = null,
    ): void {
        $pred = strtolower(trim($predecessorTaskId));
        $succ = strtolower(trim($successorTaskId));

        if ($pred === '' || $succ === '' || $pred === $succ) {
            throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'tasks.dependency_cycle_detected',
                detail: 'Self-referencing task dependency cycle detected.',
                context: ['predecessor_task_id' => $pred, 'successor_task_id' => $succ],
            );
        }

        if ($existingEdges === null && $this->graph !== null) {
            if ($this->graph->wouldCreateCycle($companyId, $pred, $succ)) {
                throw new DomainProblem(
                    category: ProblemCategory::Validation,
                    errorCode: 'tasks.dependency_cycle_detected',
                    detail: sprintf('Linking "%s -> %s" would create a cycle in the task dependency DAG.', $pred, $succ),
                    context: ['predecessor_task_id' => $pred, 'successor_task_id' => $succ],
                );
            }

            return;
        }

        $edges = $existingEdges ?? [];
        /** @var array<string, list<string>> $adjacency */
        $adjacency = [];
        foreach ($edges as $edge) {
            $u = strtolower($edge->predecessorTaskId);
            $v = strtolower($edge->successorTaskId);
            $adjacency[$u][] = $v;
        }

        $visited = [$succ => true];
        $stack = [$succ];

        while ($stack !== []) {
            $current = array_pop($stack);
            if ($current === $pred) {
                throw new DomainProblem(
                    category: ProblemCategory::Validation,
                    errorCode: 'tasks.dependency_cycle_detected',
                    detail: sprintf('Linking "%s -> %s" would create a cycle in the task dependency DAG.', $pred, $succ),
                    context: ['predecessor_task_id' => $pred, 'successor_task_id' => $succ],
                );
            }

            foreach ($adjacency[$current] ?? [] as $next) {
                if (! isset($visited[$next])) {
                    $visited[$next] = true;
                    $stack[] = $next;
                }
            }
        }
    }
}
