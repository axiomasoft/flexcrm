<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Spreadsheets\Application\Queries;

use Closure;
use FlexCrm\Modules\Spreadsheets\Domain\Problems\SpreadsheetsProblems;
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
 * MCP `sheets_describe_workbook` — describes sheets, dimensions, and protected ranges.
 */
#[Operation(
    id: 'sheets.workbooks.describe',
    mutation: false,
    idempotency: IdempotencyPolicy::NONE,
    hitl: HitlPolicy::NONE,
    summary: 'Describe a spreadsheet workbook: sheets, dimensions, and protected ranges.',
)]
#[ExposeRest(method: HttpMethod::GET, path: '/api/v1/sheets/workbooks/{nodeId}')]
#[ExposeWire(
    path: '/internal/v1/sheets/workbooks/describe',
    allowedCallers: ['files', 'ai'],
    mutation: false,
)]
#[ExposeMcp(
    name: 'sheets_describe_workbook',
    description: 'Describe a spreadsheet workbook: sheets, dimensions, and protected ranges.',
    readOnlyHint: true,
)]
#[RequiresPermission('sheets.workbook.view')]
#[RequiresEntitlement(featureKey: 'sheets.core.enabled', appSlot: 'addon:sheets')]
final readonly class DescribeWorkbookQuery
{
    private const string UUID_PATTERN = '/\A[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}\z/i';

    /**
     * @param Closure(string, string, string, OperationContext): ?array<string, mixed> $workbookLoader
     */
    public function __construct(private Closure $workbookLoader) {}

    #[\NoDiscard]
    public function execute(DescribeWorkbookInput $input, OperationContext $ctx): DescribeWorkbookOutput
    {
        if (preg_match(self::UUID_PATTERN, $input->nodeId) !== 1) {
            throw SpreadsheetsProblems::fromCode('validation_failed', 422, detail: 'Valid nodeId UUID is required.');
        }

        $companyId = $ctx->activeCompanyId?->value ?? throw SpreadsheetsProblems::fromCode('scope_required', 403);
        $workbook = ($this->workbookLoader)($ctx->accountId->value, $companyId, strtolower($input->nodeId), $ctx);

        if ($workbook === null) {
            throw SpreadsheetsProblems::fromCode('workbook_not_found', 404, detail: 'Spreadsheet workbook not found.');
        }

        /** @var list<array{sheet_id: string, name: string, row_count: int, col_count: int}> $sheets */
        $sheets = array_values((array) ($workbook['sheets'] ?? []));
        /** @var list<array{sheet_id: string, range: string, read_only: bool}> $protectedRanges */
        $protectedRanges = array_values((array) ($workbook['protected_ranges'] ?? []));

        return new DescribeWorkbookOutput(
            nodeId: strtolower($input->nodeId),
            unitId: (string) ($workbook['unit_id'] ?? ''),
            workbookRev: ReadSheetRangeQuery::requireWorkbookRevision($workbook['workbook_rev'] ?? null),
            sheets: $sheets,
            protectedRanges: $protectedRanges,
            legalHoldActive: (bool) ($workbook['legal_hold_active'] ?? false),
        );
    }
}

final readonly class DescribeWorkbookInput
{
    public function __construct(public string $nodeId) {}
}

final readonly class DescribeWorkbookOutput
{
    /**
     * @param list<array{sheet_id: string, name: string, row_count: int, col_count: int}> $sheets
     * @param list<array{sheet_id: string, range: string, read_only: bool}> $protectedRanges
     */
    public function __construct(
        public string $nodeId,
        public string $unitId,
        public int $workbookRev,
        public array $sheets,
        public array $protectedRanges,
        public bool $legalHoldActive = false,
    ) {}
}
