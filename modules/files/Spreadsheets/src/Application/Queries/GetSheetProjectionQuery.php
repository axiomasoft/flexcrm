<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Spreadsheets\Application\Queries;

use FlexCrm\Modules\Spreadsheets\Application\Dtos\GetSheetProjectionInput;
use FlexCrm\Modules\Spreadsheets\Application\Dtos\SheetExecutionScope;
use FlexCrm\Modules\Spreadsheets\Application\Dtos\SheetPayloadOutput;
use FlexCrm\Modules\Spreadsheets\Contracts\SheetProjectionReader;
use FlexCrm\Modules\Spreadsheets\Contracts\SheetRangeDto;
use FlexCrm\Modules\Spreadsheets\Domain\Problems\SpreadsheetsProblems;
use FlexCrm\Modules\Spreadsheets\Domain\Shared\IdleTransaction;
use FlexCrm\Modules\Spreadsheets\Infrastructure\Vaulter\FilesSheetScope;
use FlexCrm\Modules\Spreadsheets\Infrastructure\Vaulter\FilesSheetTarget;
use FlexCrm\Sdk\Attributes\ExposeMcp;
use FlexCrm\Sdk\Attributes\ExposeRest;
use FlexCrm\Sdk\Attributes\FromQuery;
use FlexCrm\Sdk\Attributes\FromRoute;
use FlexCrm\Sdk\Attributes\HttpMethod;
use FlexCrm\Sdk\Attributes\Operation;
use FlexCrm\Sdk\Attributes\RequiresEntitlement;
use FlexCrm\Sdk\Attributes\RequiresPermission;
use FlexCrm\Sdk\Operations\OperationContext;
use InvalidArgumentException;
use Vaulter\Sheets\Data\WorkbookMarker;

#[Operation(id: 'files.sheets.projection', mutation: false, summary: 'Read a spreadsheet range projection')]
#[ExposeRest(method: HttpMethod::GET, path: '/api/v1/sheets/{node}/projection')]
#[ExposeMcp(name: 'files_read_sheet_range', description: 'Read cell values and marker from a spreadsheet range.', readOnlyHint: true)]
#[RequiresPermission('files.sheet.read')]
#[RequiresEntitlement(featureKey: 'files.sheets.enabled')]
final readonly class GetSheetProjectionQuery
{
    public function __construct(
        private SheetProjectionReader $projections,
        private IdleTransaction $idle,
        private ?SheetExecutionScope $executionScope = null,
    ) {}

    #[\NoDiscard]
    public function execute(#[FromRoute] #[FromQuery] GetSheetProjectionInput $in, OperationContext $ctx): SheetPayloadOutput
    {
        $this->idle->assertIdle();
        $exec = $this->executionScope ?? throw SpreadsheetsProblems::fromCode('forbidden', 403);

        $limit = filter_var($in->limit, FILTER_VALIDATE_INT);
        if ($limit === false) {
            throw SpreadsheetsProblems::fromCode('invalid_command', 422);
        }
        try {
            $selection = new SheetRangeDto($in->sheetId, $in->range, $limit);
        } catch (InvalidArgumentException) {
            throw SpreadsheetsProblems::fromCode('invalid_command', 422);
        }

        $result = $this->projections->read(
            new FilesSheetScope($exec->scope),
            new FilesSheetTarget($exec->driveContext, $in->node),
            $selection,
        );

        return new SheetPayloadOutput([
            'data' => [
                'marker' => new WorkbookMarker($result->generation, $result->position, $result->contentHash),
                'ranges' => $result->ranges,
            ],
        ]);
    }
}
