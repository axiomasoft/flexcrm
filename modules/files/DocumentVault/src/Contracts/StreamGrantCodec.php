<?php

declare(strict_types=1);

namespace FlexCrm\Modules\DocumentVault\Contracts;

interface StreamGrantCodec
{
    public function seal(string $payload): string;

    public function open(string $payload): string;
}
