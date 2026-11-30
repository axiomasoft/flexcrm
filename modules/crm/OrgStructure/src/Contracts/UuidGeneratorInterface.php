<?php

declare(strict_types=1);

namespace FlexCrm\Modules\OrgStructure\Contracts;

interface UuidGeneratorInterface
{
    public function nextUuidV7(): string;
}
