<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Spreadsheets\Infrastructure\Runtime;

use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Scope\ScopeContext;
use FlexCrm\Modules\Spreadsheets\Contracts\SheetProjectionReader;
use FlexCrm\Modules\Spreadsheets\Contracts\SheetRangeDto;
use FlexCrm\Modules\Spreadsheets\Domain\Problems\SpreadsheetsProblems;
use FlexCrm\Modules\Spreadsheets\Infrastructure\Vaulter\FilesSheetScope;
use FlexCrm\Modules\Spreadsheets\Infrastructure\Vaulter\FilesSheetTarget;
use Illuminate\Http\Request;
use InvalidArgumentException;
use Vaulter\Drive\Operations\DriveContext;
use Vaulter\Sheets\Contracts\WorkbookRangeReader;
use Vaulter\Sheets\Data\WorkbookMarker;
use Vaulter\Sheets\Data\WorkbookProblem;

final readonly class AuthorizedWorkbookRangeReader implements WorkbookRangeReader
{
    public function __construct(private Request $request, private SheetProjectionReader $projections) {}

    public function readMarkedRange(
        DriveContext $context,
        string $node,
        string $sheet,
        string $range,
        int $maxCells,
        array $fields = [],
    ): array {
        $scope = $this->request->attributes->get(ScopeContext::class);
        if (!$scope instanceof ScopeContext) {
            throw new WorkbookProblem('forbidden', 403);
        }
        try {
            $selection = new SheetRangeDto($sheet, $range, $maxCells, $fields);
            $result = $this->projections->read(
                new FilesSheetScope($scope),
                new FilesSheetTarget($context, $node),
                $selection,
            );
        } catch (InvalidArgumentException) {
            throw new WorkbookProblem('invalid_command', 422);
        } catch (DomainProblem $problem) {
            throw new WorkbookProblem($problem->legacyV1Code() ?? $problem->errorCode, $problem->httpStatus(), $problem->context);
        }

        return [
            'marker' => new WorkbookMarker($result->generation, $result->position, $result->contentHash),
            'ranges' => $result->ranges,
        ];
    }
}
