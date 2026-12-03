<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Spreadsheets\Contracts;

interface SheetProjectionReader
{
    public function read(SheetScope $scope, SheetTarget $target, SheetRangeDto $selection): SheetProjectionResultDto;
}
