<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Spreadsheets\Domain\Command;

use FlexCrm\Modules\Spreadsheets\Contracts\SheetTarget;
use stdClass;

interface SheetCommandCalculatorPort
{
    public function snapshot(SheetCommandState $base): stdClass;

    /** @return array{content: object, changed_ranges: list<mixed>, checks: ?stdClass} */
    public function apply(
        SheetTarget $target,
        SheetCommandState $base,
        stdClass $prepared,
        SheetMarker $marker,
        SheetCommandInput $input,
        string $id,
    ): array;
}
