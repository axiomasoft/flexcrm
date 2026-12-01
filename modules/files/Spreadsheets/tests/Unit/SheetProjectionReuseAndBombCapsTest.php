<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Spreadsheets\Tests;

use FlexCrm\Modules\Spreadsheets\Domain\Projection\SparseWorkbookLimits;
use FlexCrm\Modules\Spreadsheets\Domain\Shared\SpreadsheetProblem;
use FlexCrm\Modules\Spreadsheets\Infrastructure\Runtime\GuardedWorkbookRuntime;
use FlexCrm\Modules\Spreadsheets\Infrastructure\Runtime\OutsideDatabaseTransaction;
use Illuminate\Database\DatabaseManager;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use stdClass;
use Vaulter\Sheets\Contracts\WorkbookRuntime;
use Vaulter\Sheets\Data\WorkbookProblem;

final class SheetProjectionReuseAndBombCapsTest extends TestCase
{
    public function testSparseCellsAtTheTwoLimitsAreAccepted(): void
    {
        SparseWorkbookLimits::check(self::workbook([999_999 => (object) [16_383 => (object) ['v' => str_repeat('я', 32_768)]]]));
        $this->addToAssertionCount(1);
    }

    public function testWorkbookWithTooManyPopulatedCellsIsRejected(): void
    {
        $row = (object) array_fill(0, 1_000, (object) ['v' => 'value']);
        SparseWorkbookLimits::check(self::workbook(array_fill(0, 250, $row)));
        $this->expectException(SpreadsheetProblem::class);
        $this->expectExceptionMessage('limit_exceeded');
        SparseWorkbookLimits::check(self::workbook(array_fill(0, 251, $row)));
    }

    #[DataProvider('invalidCells')]
    public function testInvalidCoordinateOrContentIsRejected(int $row, int $column, stdClass $cell, string $reason): void
    {
        try {
            SparseWorkbookLimits::check(self::workbook([$row => (object) [$column => $cell]]));
            self::fail('Exceeded a workbook limit.');
        } catch (SpreadsheetProblem $error) {
            self::assertSame(413, $error->status);
            self::assertSame($reason, $error->detail['reason']);
        }
    }

    public static function invalidCells(): iterable
    {
        yield 'row' => [1_000_000, 0, (object) ['v' => ''], 'cell_coordinate'];
        yield 'column' => [0, 16_384, (object) ['v' => ''], 'cell_coordinate'];
        yield 'cell characters' => [0, 0, (object) ['v' => str_repeat('я', 32_769)], 'max_cell_chars'];
        yield 'formula characters' => [0, 0, (object) ['f' => str_repeat('A', 32_769)], 'max_cell_chars'];
        yield 'rich text dataStream' => [0, 0, (object) ['p' => (object) ['body' => (object) ['dataStream' => str_repeat('я', 32_769)]]], 'max_cell_chars'];
    }

    public function testGuardedRuntimeTranslatesSparseBombToProjectionLimitExceeded(): void
    {
        $database = $this->createStub(DatabaseManager::class);
        $database->method('getConnections')->willReturn([]);
        $upstream = $this->createMock(WorkbookRuntime::class);
        $upstream->expects(self::never())->method('exchange');
        $runtime = new GuardedWorkbookRuntime($upstream, new OutsideDatabaseTransaction($database));

        try {
            $runtime->exchange((object) [
                'operation' => 'read',
                'selector' => (object) ['sparse' => true],
                'workbook' => self::workbook([1_000_000 => (object) [0 => (object) ['v' => 1]]]),
            ]);
            self::fail('Sparse bomb limit should reject.');
        } catch (WorkbookProblem $problem) {
            self::assertSame(413, $problem->status);
            self::assertSame('projection_limit_exceeded', $problem->problem);
        }
    }

    private static function workbook(array $rows): stdClass
    {
        return (object) ['native' => (object) ['sheets' => (object) ['main' => (object) ['cellData' => (object) $rows]]]];
    }
}
