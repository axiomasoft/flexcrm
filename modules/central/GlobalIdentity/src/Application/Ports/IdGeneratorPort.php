<?php

declare(strict_types=1);

namespace FlexCrm\Modules\GlobalIdentity\Application\Ports;

interface IdGeneratorPort
{
    public function uuidV7(): string;
}
