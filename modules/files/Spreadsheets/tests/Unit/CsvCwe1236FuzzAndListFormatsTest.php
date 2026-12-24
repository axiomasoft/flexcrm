<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Spreadsheets\Tests;

use FlexCrm\Modules\Spreadsheets\Domain\Exchange\CsvFormulaInjectionDefense;
use FlexCrm\Modules\Spreadsheets\Infrastructure\Exchange\GuardCsvExport;
use FlexCrm\Modules\Spreadsheets\Infrastructure\Exchange\GuardedWorkbookExchangeRuntime;
use FlexCrm\Modules\Spreadsheets\Infrastructure\Runtime\OutsideDatabaseTransaction;
use Illuminate\Database\DatabaseManager;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Vaulter\Sheets\Configuration\WorkbookLimits;
use Vaulter\Sheets\Contracts\WorkbookExchangeRuntime;
use Vaulter\Sheets\Data\WorkbookProblem;

final class CsvCwe1236FuzzAndListFormatsTest extends TestCase
{
    #[DataProvider('dangerousValues')]
    public function testNeutralizesFormulaLikeStrings(string $value): void
    {
        self::assertSame("'".$value, CsvFormulaInjectionDefense::neutralize($value));
    }

    public static function dangerousValues(): iterable
    {
        foreach (['=1', '+1+1', '-2+3', '@SUM(1,1)', "\t", "\r", "\0", '＝1'] as $value) {
            foreach (['', ' ', " \u{00a0}", '    '] as $whitespace) {
                yield [$whitespace.$value];
            }
        }
        yield ["\t=1"];
        yield ["\r+1"];
    }

    public function testGuardPreservesNumericNegativesAndQuotedRecordBoundaries(): void
    {
        $csv = new GuardCsvExport();
        $unsafe = "\xef\xbb\xbf-42.5,-1e+23,\"-42.5\",\"\r+1\",\0=1,\"a,\"\"b\"\"\nx\"\r\n";
        $safe = "\xef\xbb\xbf-42.5,-1e+23,\"'-42.5\",\"'\r+1\",\"'\0=1\",\"a,\"\"b\"\"\nx\"\r\n";
        self::assertSame($safe, $csv->sanitize($unsafe, ',', '"', "\r\n"));
        self::assertSame($safe, $csv->sanitize($safe, ',', '"', "\r\n"));
    }

    public function testGuardRejectsDisablingFormulaDefenseBeforeCallingSidecar(): void
    {
        $database = $this->createStub(DatabaseManager::class);
        $database->method('getConnections')->willReturn([]);
        $upstream = $this->createMock(WorkbookExchangeRuntime::class);
        $upstream->expects(self::never())->method('exchange');
        $runtime = new GuardedWorkbookExchangeRuntime($upstream, new OutsideDatabaseTransaction($database), new GuardCsvExport());
        $this->expectException(WorkbookProblem::class);
        $runtime->exchange((object) ['operation' => 'export', 'format' => 'csv', 'options' => (object) ['formula_injection_defense' => false]]);
    }

    public function testApplicationConfigDeclaresAListAndSeparatesPublicAndHealthUrls(): void
    {
        $config = require dirname(__DIR__, 5).'/apps/files/config/vaulter-sheets.php';
        self::assertTrue(array_is_list($config['exchange']['formats']));
        // No exchange worker is currently admitted by the host.
        self::assertSame([], WorkbookLimits::fromArray($config)->formats);
        $config['exchange']['formats'] = ['csv', 'xlsx'];
        self::assertSame(['csv', 'xlsx'], WorkbookLimits::fromArray($config)->formats);
        self::assertStringStartsWith('wss://', $config['realtime']['url']);
        self::assertStringEndsWith(':3101/health', $config['realtime']['health_url']);
    }
}
