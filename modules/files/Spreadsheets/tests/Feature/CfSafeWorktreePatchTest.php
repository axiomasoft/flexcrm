<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Spreadsheets\Tests\Feature;

use FlexCrm\Modules\Spreadsheets\Application\CfSafeWorktreePatchService;
use FlexCrm\Modules\Spreadsheets\Contracts\SheetTarget;
use FlexCrm\Modules\Spreadsheets\Domain\Command\SheetCommandCalculatorPort;
use FlexCrm\Modules\Spreadsheets\Domain\Command\SheetCommandInput;
use FlexCrm\Modules\Spreadsheets\Domain\Command\SheetCommandState;
use FlexCrm\Modules\Spreadsheets\Domain\Command\SheetMarker;
use FlexCrm\Modules\Spreadsheets\Domain\Shared\CanonicalJsonPort;
use FlexCrm\Modules\Spreadsheets\Domain\Shared\IdleTransactionPort;
use FlexCrm\Modules\Spreadsheets\Domain\Shared\SpreadsheetProblem;
use FlexCrm\Modules\Spreadsheets\Infrastructure\Exchange\GuardCsvExport;
use PHPUnit\Framework\TestCase;
use stdClass;

final class CfSafeWorktreePatchTest extends TestCase
{
    public function testDetachedPreviewShiftsWholeRangeAndLeavesLiveSnapshotUntouched(): void
    {
        $snapshot = self::workbook();
        $original = json_encode($snapshot, JSON_THROW_ON_ERROR);
        $preview = $this->service()->preview('workbook', '14', $snapshot, [
            ['kind' => 'insert_row_before', 'sheet_id' => 'estimate', 'row' => 4, 'count' => 2],
        ], static function (stdClass $draft, array $batch): array {
            self::assertSame([], $draft->native->resources);
            self::assertSame('insert_row_before', $batch[0]['kind']);
            $draft->native->sheets->estimate->cellData = (object) ['7' => (object) ['0' => (object) ['v' => 42]]];
            return ['workbook' => $draft, 'changed_ranges' => ['A5:A7']];
        });
        $rules = json_decode($preview['workbook']->native->resources[0]->data, true, flags: JSON_THROW_ON_ERROR);
        self::assertSame([['startRow' => 3, 'endRow' => 8, 'startColumn' => 0, 'endColumn' => 1]], $rules['estimate'][0]['ranges']);
        self::assertSame('cf_safe_worktree', $preview['mode']);
        self::assertTrue($preview['requires_hitl_approval']);
        self::assertSame($original, json_encode($snapshot, JSON_THROW_ON_ERROR));
    }

    public function testValueBatchCaps(): void
    {
        $batchSizes = [];
        $result = $this->service()->preview('workbook', '14', self::workbook(), [
            ['kind' => 'set_range_values', 'sheet_id' => 'estimate', 'row' => 0, 'column' => 0, 'cells' => array_fill(0, 2501, '1')],
        ], static function (stdClass $workbook, array $batch) use (&$batchSizes): array {
            self::assertCount(1, $workbook->native->resources);
            $batchSizes[] = count($batch[0]['cells']);
            return ['workbook' => $workbook, 'changed_ranges' => []];
        });
        self::assertSame([2500, 1], $batchSizes);
        self::assertSame('value_only_safe', $result['mode']);

        $this->expectException(SpreadsheetProblem::class);
        $this->expectExceptionMessage('limit_exceeded');
        $this->service()->preview('workbook', '14', self::workbook(), [
            ['kind' => 'set_range_values', 'sheet_id' => 'estimate', 'row' => 0, 'column' => 0, 'cells' => array_fill(0, 10001, '1')],
        ], static fn () => self::fail('An oversized command reached the runtime.'));
    }

    public function testCsvExportRemovesFormulaInterpretationAndPreservesNegativeNumber(): void
    {
        self::assertSame("\"'=HYPERLINK(1)\",-42.5\n",
            (new GuardCsvExport())->sanitize("=HYPERLINK(1),-42.5\n", ',', '"', "\n"));
    }

    public function testCandidateAdapterSendsOneBasedSetValuesAndFormulaCommands(): void
    {
        $target = $this->createStub(SheetTarget::class);
        $target->method('nodeId')->willReturn('node');
        $snapshot = self::workbook();
        $base = new SheetCommandState('workbook', 'node', SheetCommandState::DOCUMENT_TYPE, 'command', null,
            false, new SheetMarker(1, 14, str_repeat('a', 64)), true, $snapshot);
        $json = $this->createStub(CanonicalJsonPort::class);
        $json->method('sha256')->willReturn(str_repeat('b', 64));
        $calculator = $this->createMock(SheetCommandCalculatorPort::class);
        $calculator->expects(self::exactly(2))->method('snapshot')->willReturnCallback(
            static fn (SheetCommandState $state): stdClass => $state->content,
        );
        $calculator->expects(self::once())->method('apply')->willReturnCallback(
            static function (SheetTarget $_target, SheetCommandState $_base, stdClass $draft, SheetMarker $_marker,
                SheetCommandInput $input): array {
                [$value, $formula] = $input->command->commands;
                self::assertSame(['set_values', 2, 3], [$value->kind, $value->row, $value->column]);
                self::assertSame(61, $value->values[0][0]->number);
                self::assertSame(['set_formula', 2, 4, '=ROUND(C2,2)'], [$formula->kind, $formula->row, $formula->column, $formula->formula]);
                return ['content' => $draft, 'changed_ranges' => [['sheet_id' => 'estimate', 'range' => 'C2:D2']], 'checks' => null];
            },
        );
        $preview = $this->service()->previewWorkbook($target, $base, [
            ['kind' => 'set_range_values', 'sheet_id' => 'estimate', 'row' => 1, 'column' => 2, 'cells' => [
                ['before' => ['number' => 65], 'after' => ['number' => 61]],
                ['before' => null, 'after' => ['formula' => '=ROUND(C2,2)']],
            ]],
        ], $calculator, $json);
        self::assertSame('"node.1.14"', $preview['base_revision']);
        self::assertMatchesRegularExpression('/^[0-9a-f]{64}$/', $preview['preview_sha256']);
        self::assertSame([], get_object_vars($snapshot->native->sheets->estimate->cellData));
    }

    private function service(): CfSafeWorktreePatchService
    {
        $transactions = $this->createMock(IdleTransactionPort::class);
        $transactions->expects(self::atLeastOnce())->method('assertIdle');
        return new CfSafeWorktreePatchService($transactions);
    }

    private static function workbook(): stdClass
    {
        return json_decode('{"native":{"sheets":{"estimate":{"cellData":{}}},"resources":[{"name":"SHEET_CONDITIONAL_FORMATTING_PLUGIN","data":"{\\"estimate\\":[{\\"cfId\\":\\"one\\",\\"rule\\":{\\"type\\":\\"highlightCell\\"},\\"ranges\\":[{\\"startRow\\":3,\\"endRow\\":6,\\"startColumn\\":0,\\"endColumn\\":1}]}]}"}]}}',
            flags: JSON_THROW_ON_ERROR);
    }
}
