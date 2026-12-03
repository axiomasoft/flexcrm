<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Identity\Infrastructure\Adapters;

use FlexChassis\Outbox\Intent\UuidV7;
use FlexCrm\Modules\Identity\Application\Ports\IdGeneratorPort;

final readonly class UuidV7Generator implements IdGeneratorPort
{
    public function uuidV7(): string
    {
        return UuidV7::generate();
    }
}
