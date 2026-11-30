<?php

declare(strict_types=1);

namespace FlexCrm\Modules\GlobalIdentity\Infrastructure\Adapters;

use FlexChassis\Outbox\Intent\UuidV7;
use FlexCrm\Modules\GlobalIdentity\Application\Ports\IdGeneratorPort;

final readonly class UuidV7Generator implements IdGeneratorPort
{
    public function uuidV7(): string
    {
        return UuidV7::generate();
    }
}
