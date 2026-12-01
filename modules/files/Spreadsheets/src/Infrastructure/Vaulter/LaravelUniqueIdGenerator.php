<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Spreadsheets\Infrastructure\Vaulter;

use FlexCrm\Modules\Spreadsheets\Domain\Shared\UniqueIdGeneratorPort;
use Illuminate\Support\Str;

final readonly class LaravelUniqueIdGenerator implements UniqueIdGeneratorPort
{
    public function uuid7(): string
    {
        return (string) Str::uuid7();
    }
}
