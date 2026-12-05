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
                throw self::cycleDetected($pred, $succ);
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
                throw self::cycleDetected($pred, $succ);
            }

            foreach ($adjacency[$current] ?? [] as $next) {
                if (! isset($visited[$next])) {
                    $visited[$next] = true;
                    $stack[] = $next;
                }
            }
        }
    }

    /** @param list<array{from: string, to: string, ...}> $edges */
    public function assertTemplateIsAcyclic(array $edges): void
    {
        $successors = [];
        foreach ($edges as $edge) {
            $successors[strtolower($edge['from'])][] = strtolower($edge['to']);
        }

        $finished = [];
        foreach (array_keys($successors) as $node) {
            if (! isset($finished[$node])) {
                self::visit((string) $node, $successors, $finished);
            }
        }
    }

    /**
     * @param array<string|int, list<string>> $successors
     * @param array<string|int, bool> $finished Visited nodes are false while on the current DFS path.
     */
    private static function visit(string $node, array $successors, array &$finished): void
    {
        $finished[$node] = false;
        foreach ($successors[$node] ?? [] as $next) {
            if (($finished[$next] ?? null) === false) {
                throw self::cycleDetected($node, $next);
            }
            if (! isset($finished[$next])) {
                self::visit($next, $successors, $finished);
            }
        }
        $finished[$node] = true;
    }

    private static function cycleDetected(string $predecessor, string $successor): DomainProblem
    {
        return new DomainProblem(
            category: ProblemCategory::Validation,
            errorCode: 'tasks.dependency_cycle_detected',
            detail: sprintf('Linking "%s -> %s" would create a cycle in the task dependency DAG.', $predecessor, $successor),
            context: ['predecessor_task_id' => $predecessor, 'successor_task_id' => $successor],
        );
    }
}
