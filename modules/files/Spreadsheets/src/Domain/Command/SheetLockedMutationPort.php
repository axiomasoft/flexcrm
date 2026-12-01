<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Spreadsheets\Domain\Command;

interface SheetLockedMutationPort
{
    public function snapshot(): SheetCommandState;

    public function replace(object $content, int $expectedPosition): SheetMarker;
}
