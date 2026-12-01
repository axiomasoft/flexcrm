<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Spreadsheets\Tests;

use FlexCrm\Modules\DocumentVault\Infrastructure\Vaulter\OfficeFilesTransactionContext;
use FlexCrm\Modules\DocumentVault\Tests\FilesTestScope;
use FlexCrm\Modules\DocumentVault\Tests\VaultAclDatabaseTestCase;
use FlexCrm\Modules\Spreadsheets\Infrastructure\Persistence\Repositories\VaulterSheetProjectionPublisher;
use FlexCrm\Modules\Spreadsheets\Infrastructure\Persistence\Schema\SheetTables;
use Illuminate\Database\Connection;
use Illuminate\Support\Str;
use stdClass;
use Vaulter\Sheets\Content\WorkbookCodec;
use Vaulter\Sheets\Contracts\WorkbookRuntime;
use Vaulter\Sheets\Runtime\CanonicalJson;
use Vaulter\Sheets\Projections\ReadCellProjection;
use Vaulter\Sheets\Types\SpreadsheetDocumentType;

final class SheetProjectionPublicationIntegrationTest extends VaultAclDatabaseTestCase
{
    public function testHeadSwapPersistsReadyEventAndOneBasedCellsUnderTenantRls(): void
    {
        $db = $this->runtimeConnection();
        $transaction = $this->app->make(OfficeFilesTransactionContext::class);
        $projections = $this->app->make(ReadCellProjection::class);
        $company = (string) Str::uuid7();
        $other = (string) Str::uuid7();

        $scope = FilesTestScope::forCompany($company);
        [$node, $document, $sheet] = $transaction->run($db, $scope, static function (Connection $scoped) use ($company): array {
            ['drive' => $drive, 'root' => $root] = self::seedDrive($scoped, $company);
            $node = (string) Str::uuid7();
            $document = (string) Str::uuid7();
            self::seedNode($scoped, $company, $drive, $node, $root, 'document');
            $snapshot = WorkbookCodec::blank('enUS')->value();
            $sheet = $snapshot->native->sheetOrder[0];
            $snapshot->native->sheets->{$sheet}->cellData = (object) [0 => (object) [0 => (object) ['t' => 2, 'v' => -42.5]]];
            $bytes = CanonicalJson::encode($snapshot);
            $scoped->table('files.v_documents')->insert([
                'id' => $document, 'tenant_id' => $company, 'node_id' => $node, 'type' => SpreadsheetDocumentType::KEY,
                'schema_version' => 2, 'write_mode' => 'snapshot',
            ]);
            $scoped->table('files.v_document_payloads')->insert([
                'document_id' => $document, 'content' => $bytes, 'content_hash' => hash('sha256', $bytes), 'content_size' => strlen($bytes),
            ]);
            return [$node, $document, $sheet];
        });

        $runtime = $this->createMock(WorkbookRuntime::class);
        $runtime->expects(self::once())->method('exchange')->willReturnCallback(static function (stdClass $request) use ($db, $sheet): stdClass {
            self::assertSame(0, $db->transactionLevel());
            self::assertTrue($request->selector->sparse);
            $range = $request->selector->ranges[0]->range;

            return (object) ['data' => (object) ['ranges' => [(object) [
                'sheet_id' => $sheet, 'range' => $range, 'cells' => [(object) [
                    'sheet_id' => $sheet, 'a1' => 'A1', 'row' => 1, 'column' => 1,
                    'literal' => -42.5, 'display_text' => '-42.5', 'calculated_position' => 0,
                ]],
            ]]]];
        });
        $this->app->instance(WorkbookRuntime::class, $runtime);
        $publisher = $this->app->make(VaulterSheetProjectionPublisher::class);
        self::assertTrue($publisher->publish($scope, $node, 0, 0));
        self::assertTrue($publisher->publish($scope, $node, 0, 0));

        $transaction->run($db, $scope, static function (Connection $scoped) use ($projections, $node, $document, $sheet): void {
            $events = $scoped->table('files.v_outbox')->where('type', 'vaulter.sheets.projection_ready')->where('aggregate_id', $node);
            self::assertSame(1, $events->count());
            $event = json_decode($events->value('payload'), true, flags: JSON_THROW_ON_ERROR);
            $head = $projections->ready($document);
            self::assertSame($event['data']['build_id'], $head['id'] ?? null);
            $range = $projections->ranges($head, $sheet, ['A1' => [1, 1, 1, 1]], 1);
            self::assertSame(1, $range[0]->cells[0]->row);
            self::assertSame(1, $range[0]->cells[0]->column);
            self::assertSame(-42.5, $range[0]->cells[0]->literal);
        });

        $transaction->run($db, FilesTestScope::forCompany($other), static function (Connection $scoped): void {
            foreach (SheetTables::TABLES as $table) {
                self::assertSame(0, $scoped->table('files.'.$table)->count(), $table);
            }
            self::assertSame(0, $scoped->table('files.v_outbox')->where('type', 'vaulter.sheets.projection_ready')->count());
        });
    }

}
