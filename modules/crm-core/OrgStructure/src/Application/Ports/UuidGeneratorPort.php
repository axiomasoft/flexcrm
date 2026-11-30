<?php

declare(strict_types=1);

namespace FlexCrm\Modules\OrgStructure\Application\Ports;

interface UuidGeneratorPort
{
    public function nextUuidV7(): string;
}
