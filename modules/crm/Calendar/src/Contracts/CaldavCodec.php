<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Calendar\Contracts;

interface CaldavCodec
{
    /** @return array{fields:array,semantics:array} */
    public function parse(string $ical): array;

    public function render(object $record): string;
}
