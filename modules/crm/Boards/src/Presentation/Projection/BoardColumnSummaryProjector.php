<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Boards\Presentation\Projection;

/**
 * Anti-oracle FLS column aggregate summary projector (`domains/03` §6.3, `E5.4` §3.3.4):
 *
 * Redacts the numeric column total (`redacted = true`, `sum_minor = null`) whenever:
 * 1. The active role lacks `read` permission on the aggregated monetary/numeric field, OR
 * 2. `masked_rows_count > 0 && prevent_agg_inference === true` (preventing drag-and-drop
 *    subtraction attacks that would otherwise infer a single masked card's amount).
 */
final readonly class BoardColumnSummaryProjector
{
    /**
     * @return array{
     *     column_id: string,
     *     card_count: int,
     *     sum_minor: ?int,
     *     masked_rows_count: int,
     *     redacted: bool
     * }
     */
    #[\NoDiscard]
    public function projectColumnAggregate(
        string $columnId,
        int $visibleSumMinor,
        int $maskedRowsCount,
        int $totalRowsCount,
        bool $canReadField = false,
        bool $preventAggInference = true,
    ): array {
        $redacted = ! $canReadField || ($maskedRowsCount > 0 && $preventAggInference);

        return [
            'column_id' => $columnId,
            'card_count' => $totalRowsCount,
            'sum_minor' => $redacted ? null : $visibleSumMinor,
            'masked_rows_count' => $maskedRowsCount,
            'redacted' => $redacted,
        ];
    }

    /**
     * @param array<string, array{visible_sum_minor: int, masked_rows_count: int, total_rows_count: int}> $aggregatesByColumn
     * @return array<string, array{column_id: string, card_count: int, sum_minor: ?int, masked_rows_count: int, redacted: bool}>
     */
    #[\NoDiscard]
    public function projectBoardColumns(
        array $aggregatesByColumn,
        bool $canReadField = false,
        bool $preventAggInference = true,
    ): array {
        $projected = [];
        foreach ($aggregatesByColumn as $columnId => $stat) {
            $projected[$columnId] = $this->projectColumnAggregate(
                columnId: $columnId,
                visibleSumMinor: $stat['visible_sum_minor'],
                maskedRowsCount: $stat['masked_rows_count'],
                totalRowsCount: $stat['total_rows_count'],
                canReadField: $canReadField,
                preventAggInference: $preventAggInference,
            );
        }

        return $projected;
    }
}
