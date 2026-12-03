<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Identity\Application\Ports;

interface IdGenerator
{
    public function uuidV7(): string;
}
