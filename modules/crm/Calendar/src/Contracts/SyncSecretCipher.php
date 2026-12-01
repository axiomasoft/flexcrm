<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Calendar\Contracts;

interface SyncSecretCipher
{
    /** @return array{nonce:string,ciphertext:string} */
    public function encrypt(string $key, string $account, string $connection, int $version, string $plaintext): array;

    public function decrypt(string $key, string $account, string $connection, int $version, string $nonce, string $ciphertext): string;
}
