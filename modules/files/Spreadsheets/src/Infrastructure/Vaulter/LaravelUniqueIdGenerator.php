<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Spreadsheets\Infrastructure\Vaulter;

use FlexCrm\Modules\Spreadsheets\Domain\Shared\UniqueIdGenerator;
use Illuminate\Support\Str;

final readonly class LaravelUniqueIdGenerator implements UniqueIdGenerator
{
    public function uuid7(): string
    {
        return (string) Str::uuid7();
    }
}
