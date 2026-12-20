<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Spreadsheets\Tests;

use FlexCrm\Modules\DocumentVault\Infrastructure\Vaulter\OfficeFilesTransactionContext;
use FlexCrm\Modules\DocumentVault\Tests\FilesTestScope;
use FlexCrm\Modules\DocumentVault\Tests\VaultAclDatabaseTestCase;
use FlexCrm\Modules\Spreadsheets\Infrastructure\Persistence\Repositories\VaulterSheetProjectionPublisher;
use FlexCrm\Modules\Spreadsheets\Infrastructure\Persistence\Schema\SheetTables;
use FlexChassis\Kernel\Scope\SchemaSearchPath;
use FlexChassis\Kernel\Scope\ScopeContext;
use FlexChassis\Kernel\Scope\ScopeMode;
use FlexChassis\Kernel\Scope\TenantBindingExpectation;
use Illuminate\Database\Connection;
use Illuminate\Support\Str;
use stdClass;
use Vaulter\Sheets\Content\WorkbookCodec;
use Vaulter\Sheets\Contracts\WorkbookRuntime;
use Vaulter\Sheets\Runtime\CanonicalJson;
use Vaulter\Sheets\Projections\ReadCellProjection;
use Vaulter\Sheets\Types\SpreadsheetDocumentType;

require_once dirname(__DIR__, 3).'/DocumentVault/tests/Integration/DocumentAclAndHold/VaultAclDatabaseTestCase.php';
require_once dirname(__DIR__, 3).'/DocumentVault/tests/Unit/FilesTestScope.php';

final class SheetProjectionPublicationIntegrationTest extends VaultAclDatabaseTestCase
{
    public function testHeadSwapPersistsReadyEventAndOneBasedCellsUnderTenantRls(): void
    {
        $db = $this->runtimeConnection();
        $transaction = $this->app->make(OfficeFilesTransactionContext::class);
        $projections = $this->app->make(ReadCellProjection::class);
        $company = (string) Str::uuid7();
        $other = (string) Str::uuid7();

        $scope = $this->companyScope($db, $company);
        [$node, $document, $sheet] = $transaction->run($db, $scope, static function (Connection $scoped) use ($company): array {
            ['drive' => $drive, 'root' => $root] = self::seedDrive($scoped, $company);
            $node = (string) Str::uuid7();
            $document = (string) Str::uuid7();
            self::seedNode($scoped, $company, $drive, $node, $root, 'document');
            $provisions = $scoped->table('files.'.SheetTables::PROVISIONS);
            $key = (string) Str::uuid7();
            $provisions->insert([
                'tenant_id' => $company, 'project_scope' => 'drive:'.$drive,
                'subject_type' => 'org_user', 'subject_id' => FilesTestScope::ACTOR,
                'request_key' => $key, 'fingerprint' => hash('sha256', $key),
                'kind' => 'import', 'target_drive_id' => $drive, 'name' => 'isolated',
                'source_node_id' => $node, 'state' => 'processing', 'keep_until' => now()->addHour(),
            ]);
            self::assertSame('processing', $provisions->where('request_key', $key)->value('state'));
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

        $transaction->run($db, $this->companyScope($db, $other), static function (Connection $scoped): void {
            foreach ([...SheetTables::TABLES, SheetTables::PROVISIONS] as $table) {
                self::assertSame(0, $scoped->table('files.'.$table)->count(), $table);
            }
            self::assertSame(0, $scoped->table('files.v_outbox')->where('type', 'vaulter.sheets.projection_ready')->count());
        });
    }


    private function companyScope(Connection $db, string $company): ScopeContext
    {
        $marker = $db->selectOne('SELECT account_id, resource_ref, incarnation, recovery_generation FROM public.tenant_binding WHERE singleton');
        $this->app['config']->set('runtime.tenant_binding', (array) $marker);

        return new ScopeContext('flexcrm', $marker->account_id, $marker->incarnation, $company, ScopeMode::Scoped,
            [$company], FilesTestScope::ACTOR, FilesTestScope::ROLE, SchemaSearchPath::from(['files', 'ext']),
            activeRoleSlug: 'company_owner', scopeGucNoun: 'company',
            binding: new TenantBindingExpectation($marker->resource_ref, $marker->incarnation, $marker->recovery_generation));
    }
}
