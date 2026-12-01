<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Calendar\Contracts;

interface SyncKeyRing
{
    public function activeVersion(): int;

    public function key(int $version): string;
}
