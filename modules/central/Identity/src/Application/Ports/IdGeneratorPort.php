<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Identity\Application\Ports;

interface IdGeneratorPort
{
    public function uuidV7(): string;
}
