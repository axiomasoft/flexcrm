<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Organization\Contracts;

interface UuidGenerator
{
    public function nextUuidV7(): string;
}
