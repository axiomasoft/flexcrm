<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Boards\Application\Services;

use Closure;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Problem\ProblemCategory;
use FlexCrm\Modules\Boards\Domain\Entities\Board;
use FlexCrm\Modules\Boards\Domain\Entities\BoardColumn;

/**
 * Dispatches stage/column `auto_mutations` and ECA stage robots on `Boards` with
 * mandatory anti-loop fence `causation_depth <= 8` (`ADR-N25`, `E5.4` §3.3.2).
 */
final readonly class BoardAutomationTriggerBridge
{
    public const int MAX_CAUSATION_DEPTH = 8;

    /**
     * @param (Closure(array<string, mixed>): void)|null $dispatcher
     */
    public function __construct(
        private ?Closure $dispatcher = null,
    ) {}

    public function assertCausationDepthAllowed(
        Board $board,
        BoardColumn $targetColumn,
        int $causationDepth,
        bool $willTriggerEntry = true,
    ): void {
        if ($causationDepth < 0 || $causationDepth > self::MAX_CAUSATION_DEPTH) {
            throw new DomainProblem(
                ProblemCategory::Conflict,
                'boards.causation_depth_exceeded',
                sprintf(
                    'Board automation halted: causation_depth %d exceeds maximum allowed depth %d.',
                    $causationDepth,
                    self::MAX_CAUSATION_DEPTH,
                ),
                context: [
                    'board_id' => $board->id,
                    'column_id' => $targetColumn->id,
                    'causation_depth' => $causationDepth,
                    'max_causation_depth' => self::MAX_CAUSATION_DEPTH,
                ],
            );
        }

        if (! $willTriggerEntry || $board->isPersonalPlan() || $targetColumn->autoMutations === []) {
            return;
        }

        $nextDepth = $causationDepth + 1;
        if ($nextDepth > self::MAX_CAUSATION_DEPTH) {
            throw new DomainProblem(
                ProblemCategory::Conflict,
                'boards.causation_depth_exceeded',
                sprintf(
                    'Triggering column auto_mutations at causation_depth %d would exceed maximum depth %d.',
                    $causationDepth,
                    self::MAX_CAUSATION_DEPTH,
                ),
                context: [
                    'board_id' => $board->id,
                    'column_id' => $targetColumn->id,
                    'causation_depth' => $nextDepth,
                    'max_causation_depth' => self::MAX_CAUSATION_DEPTH,
                ],
            );
        }
    }

    /**
     * @return array{triggeredCount: int, nextCausationDepth: int}
     */
    #[\NoDiscard]
    public function triggerColumnEntry(
        Board $board,
        BoardColumn $targetColumn,
        string $entityType,
        string $entityId,
        int $causationDepth,
        string $correlationId,
    ): array {
        $this->assertCausationDepthAllowed($board, $targetColumn, $causationDepth, true);

        if ($board->isPersonalPlan() || $targetColumn->autoMutations === []) {
            return [
                'triggeredCount' => 0,
                'nextCausationDepth' => $causationDepth,
            ];
        }

        $nextDepth = $causationDepth + 1;

        $triggered = 0;
        foreach ($targetColumn->autoMutations as $mutationSpec) {
            if ($this->dispatcher !== null) {
                ($this->dispatcher)([
                    'board_id' => $board->id,
                    'column_id' => $targetColumn->id,
                    'entity_type' => $entityType,
                    'entity_id' => $entityId,
                    'causation_depth' => $nextDepth,
                    'correlation_id' => $correlationId,
                    'mutation' => $mutationSpec,
                ]);
            }
            ++$triggered;
        }

        return [
            'triggeredCount' => $triggered,
            'nextCausationDepth' => $nextDepth,
        ];
    }
}
