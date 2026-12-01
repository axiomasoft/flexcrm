<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Spreadsheets\Infrastructure\Vaulter;

use FlexCrm\Modules\Spreadsheets\Domain\Command\SheetCommandParserPort;
use FlexCrm\Modules\Spreadsheets\Domain\Command\SheetCommandSpec;
use FlexCrm\Modules\Spreadsheets\Domain\Shared\SpreadsheetProblem;
use stdClass;
use Vaulter\Sheets\Data\WorkbookCommand;
use Vaulter\Sheets\Data\WorkbookProblem;

final readonly class VaulterWorkbookCommandParser implements SheetCommandParserPort
{
    public function parse(stdClass $body, ?string $ifMatch): SheetCommandSpec
    {
        try {
            $wire = WorkbookCommand::fromWire($body, $ifMatch);
        } catch (WorkbookProblem $problem) {
            throw new SpreadsheetProblem($problem->problem, $problem->status, $problem->detail);
        }

        return new SheetCommandSpec($wire->id, $wire->policy, $wire->generation, $wire->ifMatch, $wire->commands);
    }
}
