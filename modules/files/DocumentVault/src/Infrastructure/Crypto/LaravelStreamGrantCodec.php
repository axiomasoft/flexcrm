<?php

declare(strict_types=1);

namespace FlexCrm\Modules\DocumentVault\Infrastructure\Crypto;

use FlexCrm\Modules\DocumentVault\Contracts\StreamGrantCodec;
use Illuminate\Contracts\Encryption\Encrypter;

final readonly class LaravelStreamGrantCodec implements StreamGrantCodec
{
    public function __construct(private Encrypter $encryption) {}

    public function seal(string $payload): string
    {
        return $this->encryption->encrypt($payload, false);
    }

    public function open(string $payload): string
    {
        return $this->encryption->decrypt($payload, false);
    }
}
