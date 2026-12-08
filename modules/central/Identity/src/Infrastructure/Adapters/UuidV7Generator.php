<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Identity\Infrastructure\Adapters;

use FlexChassis\Kernel\Identifiers\UuidV7;
use FlexCrm\Modules\Identity\Application\Ports\IdGenerator;

final readonly class UuidV7Generator implements IdGenerator
{
    public function uuidV7(): string
    {
        return UuidV7::generate();
    }
}
