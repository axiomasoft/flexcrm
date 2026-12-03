<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Boards\Domain\Contracts;

/**
 * Calculates FLS-aware column monetary/numeric totals (`visible_sum` + `masked_rows_count`)
 * without leaking row-level masked amounts (`domains/03` §6.3).
 */
interface ColumnAggregateCalculator
{
    /**
     * @param list<array{column_id: string, amount_minor: int, fls_allowed: bool}> $cardRows
     * @return array<string, array{visible_sum_minor: int, masked_rows_count: int, total_rows_count: int}>
     */
    #[\NoDiscard]
    public function calculateByColumn(string $boardId, array $cardRows = []): array;
}
