<?php

declare(strict_types=1);

namespace FlexCrm\Modules\DocumentVault\Domain\Crypto;

use RuntimeException;
use SensitiveParameter;

final class BlobDataKey
{
    public static function encode(#[SensitiveParameter] string $wrapped): string
    {
        return 'files-v1:'.base64_encode($wrapped);
    }

    public static function decode(#[SensitiveParameter] string $envelope): string
    {
        $wrapped = str_starts_with($envelope, 'files-v1:') ? base64_decode(substr($envelope, 9), true) : false;

        return is_string($wrapped) && $wrapped !== '' ? $wrapped : throw new RuntimeException('Vault blob has an invalid key envelope.');
    }

    public static function identity(string $tenant, string $key, string $sha256, int $size): string
    {
        return json_encode([$tenant, $key, $sha256, $size], JSON_THROW_ON_ERROR);
    }
}
