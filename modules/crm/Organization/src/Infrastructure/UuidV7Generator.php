<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Organization\Infrastructure;

use FlexChassis\Outbox\Intent\UuidV7;
use FlexCrm\Modules\Organization\Application\Ports\UuidGeneratorPort;

final class UuidV7Generator implements UuidGeneratorPort
{
    public function nextUuidV7(): string
    {
        return UuidV7::generate();
    }
}
