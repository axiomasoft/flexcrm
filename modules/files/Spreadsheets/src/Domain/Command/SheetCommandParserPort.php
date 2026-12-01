<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Spreadsheets\Domain\Command;

use stdClass;

interface SheetCommandParserPort
{
    public function parse(stdClass $body, ?string $ifMatch): SheetCommandSpec;
}
