<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Spreadsheets\Domain\Command;

use FlexCrm\Modules\Spreadsheets\Contracts\SheetScope;
use FlexCrm\Modules\Spreadsheets\Contracts\SheetTarget;

interface SheetPermissionFence
{
    /** @param array{global:int,drive:int,node:int,subject:int} $expected */
    public function assertCurrent(SheetScope $scope, SheetTarget $target, array $expected): void;
}
