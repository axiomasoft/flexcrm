<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Spreadsheets\Domain\Shared;

interface UniqueIdGenerator
{
    public function uuid7(): string;
}
