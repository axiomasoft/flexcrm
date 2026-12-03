<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Spreadsheets\Infrastructure\Vaulter;

use FlexCrm\Modules\Spreadsheets\Domain\Command\SheetCommandParser;
use FlexCrm\Modules\Spreadsheets\Domain\Command\SheetCommandSpec;
use FlexCrm\Modules\Spreadsheets\Domain\Problems\SpreadsheetsProblems;
use stdClass;
use Vaulter\Sheets\Data\WorkbookCommand;
use Vaulter\Sheets\Data\WorkbookProblem;

final readonly class VaulterWorkbookCommandParser implements SheetCommandParser
{
    public function parse(stdClass $body, ?string $ifMatch): SheetCommandSpec
    {
        try {
            $wire = WorkbookCommand::fromWire($body, $ifMatch);
        } catch (WorkbookProblem $problem) {
            throw SpreadsheetsProblems::fromCode($problem->problem, $problem->status, $problem->detail);
        }

        return new SheetCommandSpec($wire->id, $wire->policy, $wire->generation, $wire->ifMatch, $wire->commands);
    }
}
