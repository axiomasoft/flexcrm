<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Boards\Tests\Unit;

use FlexCrm\Modules\Boards\Infrastructure\Persistence\PgColumnAggregateQuery;
use FlexCrm\Modules\Boards\Presentation\Projection\BoardColumnSummaryProjector;
use PHPUnit\Framework\TestCase;

final class BoardColumnSummaryProjectorTest extends TestCase
{
    private const string BOARD_ID = '0194f3a0-1001-7000-8000-000000000001';

    private const string COL_OPEN = '0194f3a0-2001-7000-8000-000000000001';

    private const string COL_MIXED = '0194f3a0-2002-7000-8000-000000000002';

    public function test_returns_sum_when_zero_masked_rows(): void
    {
        $calculator = new PgColumnAggregateQuery();
        $projector = new BoardColumnSummaryProjector();

        $rawTotals = $calculator->calculateByColumn(self::BOARD_ID, [
            ['column_id' => self::COL_OPEN, 'amount_minor' => 150_000, 'fls_allowed' => true],
            ['column_id' => self::COL_OPEN, 'amount_minor' => 250_000, 'fls_allowed' => true],
        ]);

        $projected = $projector->projectBoardColumns($rawTotals, canReadField: true, preventAggInference: true);
        self::assertArrayHasKey(self::COL_OPEN, $projected);
        self::assertFalse($projected[self::COL_OPEN]['redacted']);
        self::assertSame(400_000, $projected[self::COL_OPEN]['sum_minor']);
        self::assertSame(0, $projected[self::COL_OPEN]['masked_rows_count']);
        self::assertSame(2, $projected[self::COL_OPEN]['card_count']);
    }

    public function test_redacts_aggregate_when_masked_rows_exist_and_prevent_inference(): void
    {
        $calculator = new PgColumnAggregateQuery();
        $projector = new BoardColumnSummaryProjector();

        $rawTotals = $calculator->calculateByColumn(self::BOARD_ID, [
            ['column_id' => self::COL_MIXED, 'amount_minor' => 100_000, 'fls_allowed' => true],
            ['column_id' => self::COL_MIXED, 'amount_minor' => 999_900, 'fls_allowed' => false],
        ]);

        // 1. With prevent_agg_inference = true and masked_rows_count = 1 -> sum MUST be null & redacted = true!
        $redactedResult = $projector->projectBoardColumns($rawTotals, canReadField: true, preventAggInference: true);
        self::assertTrue($redactedResult[self::COL_MIXED]['redacted']);
        self::assertNull($redactedResult[self::COL_MIXED]['sum_minor']);
        self::assertSame(1, $redactedResult[self::COL_MIXED]['masked_rows_count']);
        self::assertSame(2, $redactedResult[self::COL_MIXED]['card_count']);

        // 2. Without read permission on the field -> redacted = true even when 0 masked rows!
        $noReadPerm = $projector->projectColumnAggregate(
            columnId: self::COL_OPEN,
            visibleSumMinor: 500_000,
            maskedRowsCount: 0,
            totalRowsCount: 3,
            canReadField: false,
            preventAggInference: false,
        );
        self::assertTrue($noReadPerm['redacted']);
        self::assertNull($noReadPerm['sum_minor']);
    }
}
