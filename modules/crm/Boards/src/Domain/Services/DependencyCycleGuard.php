<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Boards\Domain\Services;

use DateTimeImmutable;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Problem\ProblemCategory;
use FlexCrm\Modules\Boards\Domain\Contracts\WorkCalendarReader;
use FlexCrm\Modules\Boards\Domain\Entities\EntityDependency;

/**
 * Validates `FS/SS/FF/SF` dependency DAG acyclicity (`boards.dependency_cycle_detected`)
 * and calculates working-minute lag boundaries via `WorkCalendarReader` (`ADR-N15`, `CF-18`).
 */
final readonly class DependencyCycleGuard
{
    public function __construct(
        private ?WorkCalendarReader $workCalendar = null,
    ) {}

    /**
     * Asserts that adding `$candidate` (`predecessor -> successor`) to `$existingEdges` creates no cycle.
     *
     * @param list<EntityDependency> $existingEdges
     */
    public function assertAcyclic(array $existingEdges, EntityDependency $candidate): void
    {
        $predKey = strtolower($candidate->predecessorKey());
        $succKey = strtolower($candidate->successorKey());

        if ($predKey === $succKey) {
            throw new DomainProblem(
                ProblemCategory::Conflict,
                'boards.dependency_cycle_detected',
                'Self-referencing entity dependency cycle detected.',
                context: ['node' => $predKey],
            );
        }

        /** @var array<string, list<string>> $adj */
        $adj = [];
        foreach ($existingEdges as $edge) {
            $u = strtolower($edge->predecessorKey());
            $v = strtolower($edge->successorKey());
            $adj[$u][] = $v;
        }

        // Check if $predKey is already reachable from $succKey in existing graph
        $visited = [$succKey => true];
        $stack = [$succKey];

        while ($stack !== []) {
            $current = array_pop($stack);
            if ($current === $predKey) {
                throw new DomainProblem(
                    ProblemCategory::Conflict,
                    'boards.dependency_cycle_detected',
                    sprintf('Adding %s dependency "%s -> %s" introduces a cycle in the DAG.', $candidate->depType, $predKey, $succKey),
                    context: [
                        'predecessor' => $predKey,
                        'successor' => $succKey,
                        'dep_type' => $candidate->depType,
                    ],
                );
            }

            foreach ($adj[$current] ?? [] as $next) {
                if (! isset($visited[$next])) {
                    $visited[$next] = true;
                    $stack[] = $next;
                }
            }
        }
    }

    /**
     * Resolves the earliest constrained successor timestamp (`start` for `FS`/`SS`, `finish` for `FF`/`SF`)
     * given predecessor start/finish timestamps and `lag_work_minutes` over `WorkCalendarReader`.
     *
     * @return array{constrainedBoundary: 'start'|'finish', earliestAt: DateTimeImmutable}
     */
    #[\NoDiscard]
    public function calculateSuccessorConstraint(
        EntityDependency $dependency,
        DateTimeImmutable $predecessorStart,
        DateTimeImmutable $predecessorFinish,
        string $companyId,
    ): array {
        [$anchor, $targetBoundary] = match ($dependency->depType) {
            'FS' => [$predecessorFinish, 'start'],
            'SS' => [$predecessorStart, 'start'],
            'FF' => [$predecessorFinish, 'finish'],
            'SF' => [$predecessorStart, 'finish'],
            default => throw new DomainProblem(
                ProblemCategory::Validation,
                'boards.invalid_dependency_type',
                sprintf('Unsupported dependency type "%s".', $dependency->depType),
            ),
        };

        $shifted = $this->workCalendar !== null
            ? $this->workCalendar->addWorkMinutes($anchor, $dependency->lagWorkMinutes, $companyId)
            : $anchor->modify(($dependency->lagWorkMinutes >= 0 ? '+' : '').$dependency->lagWorkMinutes.' minutes');

        return [
            'constrainedBoundary' => $targetBoundary,
            'earliestAt' => $shifted,
        ];
    }
}
