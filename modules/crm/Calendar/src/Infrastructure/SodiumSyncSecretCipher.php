<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Calendar\Infrastructure;

use FlexCrm\Modules\Calendar\Contracts\SyncSecretCipher;
use DateTimeImmutable;
use SensitiveParameter;

final class SodiumSyncSecretCipher implements SyncSecretCipher
{
    /** @return array{nonce:string,ciphertext:string} */
    public function encrypt(#[SensitiveParameter] string $key, string $account, string $connection, int $version,
        #[SensitiveParameter] string $plaintext): array
    {
        $nonce = random_bytes(SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_NPUBBYTES);

        return ['nonce' => $nonce, 'ciphertext' => sodium_crypto_aead_xchacha20poly1305_ietf_encrypt(
            $plaintext, $this->aad($account, $connection, $version), $nonce, $key,
        )];
    }

    public function decrypt(#[SensitiveParameter] string $key, string $account, string $connection, int $version,
        string $nonce, #[SensitiveParameter] string $ciphertext): string
    {
        $plaintext = sodium_crypto_aead_xchacha20poly1305_ietf_decrypt(
            $ciphertext, $this->aad($account, $connection, $version), $nonce, $key,
        );
        if ($plaintext === false) {
            throw new \RuntimeException('Calendar credential authentication failed.');
        }

        return $plaintext;
    }

    public static function rotationStatus(DateTimeImmutable $rotated, DateTimeImmutable $now): string
    {
        return match (true) {
            $now > $rotated->modify('+365 days') => 'overdue_alert',
            $now >= $rotated->modify('+180 days') => 'soft_due',
            default => 'ok',
        };
    }

    private function aad(string $account, string $connection, int $version): string
    {
        return $account.'|'.$connection.'|'.$version;
    }
}
