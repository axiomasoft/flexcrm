<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Spreadsheets\Domain\Command;

use Closure;
use FlexCrm\Modules\Spreadsheets\Contracts\SheetScope;
use FlexCrm\Modules\Spreadsheets\Contracts\SheetTarget;

interface SheetDocumentMutationPort
{
    /** @template T
     * @param Closure(SheetLockedMutationPort): T $work
     * @return T
     */
    public function run(SheetScope $scope, SheetTarget $target, Closure $work): mixed;
}
