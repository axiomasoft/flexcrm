<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Spreadsheets\Domain\Command;

use stdClass;

interface SheetCommandParser
{
    public function parse(stdClass $body, ?string $ifMatch): SheetCommandSpec;
}
