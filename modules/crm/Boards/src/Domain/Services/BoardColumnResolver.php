<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Boards\Domain\Services;

use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Problem\ProblemCategory;
use FlexCrm\Modules\Boards\Domain\Entities\Board;
use FlexCrm\Modules\Boards\Domain\Entities\BoardCardPosition;
use FlexCrm\Modules\Boards\Domain\Entities\BoardColumn;

/**
 * Resolves effective board columns and WIP constraints across the 3 canonical board modes (`CF-17`):
 * - `stage_backed`: columns bound to domain `linked_stage_id`
 * - `board_custom`: custom Kanban/Scrum columns with `wip_limit_soft` warning and `wip_limit_hard` reject
 * - `personal_plan`: unpositioned cards project via `COALESCE` into `is_default_unplanned = true`, 0 notifications
 */
final readonly class BoardColumnResolver
{
    /**
     * @param list<BoardColumn> $columns
     */
    #[\NoDiscard]
    public function resolveEffectiveColumn(
        Board $board,
        array $columns,
        ?BoardCardPosition $position,
        ?string $entityStageId = null,
    ): BoardColumn {
        $byId = [];
        $byStage = [];
        $defaultUnplanned = null;

        foreach ($columns as $col) {
            $byId[$col->id] = $col;
            if ($col->linkedStageId !== null) {
                $byStage[$col->linkedStageId] = $col;
            }
            if ($col->isDefaultUnplanned && $defaultUnplanned === null) {
                $defaultUnplanned = $col;
            }
        }

        if ($columns === []) {
            throw new DomainProblem(
                ProblemCategory::Conflict,
                'boards.no_columns_configured',
                'Board has no configured columns.',
                context: ['board_id' => $board->id],
            );
        }

        if ($board->isStageBacked() && $entityStageId !== null && isset($byStage[$entityStageId])) {
            return $byStage[$entityStageId];
        }

        if ($position !== null && isset($byId[$position->columnId])) {
            return $byId[$position->columnId];
        }

        if ($board->isPersonalPlan()) {
            if ($defaultUnplanned !== null) {
                return $defaultUnplanned;
            }
        }

        return $defaultUnplanned ?? $columns[0];
    }

    /**
     * Evaluates WIP limits when moving a card into `$targetColumn` (`board_custom` mode).
     *
     * @return array{wipSoftWarning: bool, projectedCount: int}
     */
    #[\NoDiscard]
    public function checkWipLimitsOnMove(
        Board $board,
        BoardColumn $targetColumn,
        int $currentTargetColumnCount,
        bool $alreadyInTargetColumn,
    ): array {
        $projectedCount = $alreadyInTargetColumn
            ? $currentTargetColumnCount
            : $currentTargetColumnCount + 1;

        if ($board->isBoardCustom() && ! $alreadyInTargetColumn && $targetColumn->wipLimitHard !== null) {
            if ($projectedCount > $targetColumn->wipLimitHard) {
                throw new DomainProblem(
                    ProblemCategory::Conflict,
                    'boards.wip_hard_limit_exceeded',
                    sprintf(
                        'Moving card into column "%s" exceeds wip_limit_hard (%d/%d).',
                        $targetColumn->title,
                        $projectedCount,
                        $targetColumn->wipLimitHard,
                    ),
                    context: [
                        'board_id' => $board->id,
                        'column_id' => $targetColumn->id,
                        'projected_count' => $projectedCount,
                        'wip_limit_hard' => $targetColumn->wipLimitHard,
                    ],
                );
            }
        }

        $wipSoftWarning = $targetColumn->wipLimitSoft !== null && $projectedCount > $targetColumn->wipLimitSoft;

        return [
            'wipSoftWarning' => $wipSoftWarning,
            'projectedCount' => $projectedCount,
        ];
    }

    #[\NoDiscard]
    public function shouldEmitMoveNotifications(Board $board): bool
    {
        return ! $board->isPersonalPlan();
    }
}
