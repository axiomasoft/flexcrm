<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Organization\Infrastructure;

use FlexChassis\Kernel\Identifiers\UuidV7;
use FlexCrm\Modules\Organization\Contracts\UuidGenerator;

final class UuidV7Generator implements UuidGenerator
{
    public function nextUuidV7(): string
    {
        return UuidV7::generate();
    }
}
