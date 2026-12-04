<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Spreadsheets\Application\Actions;

use Closure;
use FlexCrm\Modules\Spreadsheets\Domain\Exchange\CsvFormulaInjectionDefense;
use FlexCrm\Modules\Spreadsheets\Domain\Problems\SpreadsheetsProblems;
use FlexCrm\Modules\Spreadsheets\Domain\Shared\IdleTransaction;
use FlexCrm\Sdk\Attributes\ExposeMcp;
use FlexCrm\Sdk\Attributes\ExposeRest;
use FlexCrm\Sdk\Attributes\ExposeWire;
use FlexCrm\Sdk\Attributes\HitlPolicy;
use FlexCrm\Sdk\Attributes\HttpMethod;
use FlexCrm\Sdk\Attributes\IdempotencyPolicy;
use FlexCrm\Sdk\Attributes\Operation;
use FlexCrm\Sdk\Attributes\RequiresEntitlement;
use FlexCrm\Sdk\Attributes\RequiresPermission;
use FlexCrm\Sdk\Operations\OperationContext;

/**
 * MCP `sheets_export_range_csv` — exports up to 2,000 rows to CSV with mandatory
 * CWE-1236 formula injection neutralization (`=`, `+`, `-`, `@`, `\t`, `\r`).
 */
#[Operation(
    id: 'sheets.ranges.export_csv',
    mutation: true,
    idempotency: IdempotencyPolicy::REQUIRED_JCS_24H,
    hitl: HitlPolicy::OPTIONAL_ELICITATION,
    summary: 'Export up to 2,000 spreadsheet rows to CSV with CWE-1236 formula neutralization.',
)]
#[ExposeRest(method: HttpMethod::POST, path: '/api/v1/sheets/workbooks/{nodeId}/export-csv')]
#[ExposeWire(
    path: '/internal/v1/sheets/ranges/export-csv',
    allowedCallers: ['files', 'ai'],
    mutation: true,
)]
#[ExposeMcp(
    name: 'sheets_export_range_csv',
    description: 'Export up to 2000 rows from a spreadsheet range to CSV with mandatory CWE-1236 neutralization.',
    idempotentHint: true,
)]
#[RequiresPermission('sheets.workbook.export')]
#[RequiresEntitlement(featureKey: 'sheets.core.enabled', appSlot: 'addon:sheets')]
final readonly class ExportRangeCsvAction
{
    public const int MAX_ROWS = 2000;
    private const string UUID_PATTERN = '/\A[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}\z/i';

    /**
     * @param Closure(string, string, string, string, string, OperationContext): list<list<scalar|null>> $rowsProvider
     */
    public function __construct(
        private Closure $rowsProvider,
        private IdleTransaction $idle,
    ) {}

    #[\NoDiscard]
    public function execute(ExportRangeCsvInput $input, OperationContext $ctx): ExportRangeCsvOutput
    {
        $this->idle->assertIdle();

        if (preg_match(self::UUID_PATTERN, $input->nodeId) !== 1
            || trim($input->sheetId) === ''
            || trim($input->range) === '') {
            throw SpreadsheetsProblems::fromCode('validation_failed', 422, detail: 'Valid nodeId, sheetId, and range are required.');
        }

        $companyId = $ctx->activeCompanyId?->value ?? throw SpreadsheetsProblems::fromCode('scope_required', 403);
        $rows = ($this->rowsProvider)(
            $ctx->accountId->value,
            $companyId,
            strtolower($input->nodeId),
            $input->sheetId,
            $input->range,
            $ctx,
        );

        if (count($rows) > self::MAX_ROWS) {
            throw SpreadsheetsProblems::fromCode(
                'row_limit_exceeded',
                422,
                detail: sprintf('CSV export exceeds maximum of %d rows.', self::MAX_ROWS),
            );
        }

        $lines = [];
        foreach ($rows as $row) {
            $encoded = [];
            foreach ($row as $cell) {
                $raw = $cell === null ? '' : (string) $cell;
                $safe = is_int($cell) ? $raw : CsvFormulaInjectionDefense::neutralize($raw);
                $encoded[] = self::csvEscape($safe);
            }
            $lines[] = implode(',', $encoded);
        }

        return new ExportRangeCsvOutput(
            nodeId: strtolower($input->nodeId),
            rowCount: count($rows),
            csvContent: implode("\r\n", $lines).($lines !== [] ? "\r\n" : ''),
            outboxEvent: 'sheets.export.completed.v1',
        );
    }

    private static function csvEscape(string $value): string
    {
        if (strpbrk($value, ",\"\r\n") !== false) {
            return '"'.str_replace('"', '""', $value).'"';
        }

        return $value;
    }
}

final readonly class ExportRangeCsvInput
{
    public function __construct(
        public string $nodeId,
        public string $sheetId,
        public string $range,
    ) {}
}

final readonly class ExportRangeCsvOutput
{
    public function __construct(
        public string $nodeId,
        public int $rowCount,
        public string $csvContent,
        public string $outboxEvent,
    ) {}
}
