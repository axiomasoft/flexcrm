<?php

declare(strict_types=1);

namespace FlexCrm\Modules\DocumentVault\Infrastructure\Crypto;

use FlexCrm\Modules\DocumentVault\Contracts\VaultKeyManagement;
use InvalidArgumentException;
use RuntimeException;
use SensitiveParameter;
use Vaulter\Media\Encryption\KeyManagementPort;

final class FlexCrmKeyManagementPort implements KeyManagementPort, VaultKeyManagement
{
    /** @param array<string, string> $keys Preloaded immutable KEKs indexed by UUID. */
    public function __construct(private readonly string $activeKeyId, #[SensitiveParameter] private array $keys)
    {
        if (!isset($keys[$activeKeyId])) {
            throw new InvalidArgumentException('An active Vault key is required.');
        }

        foreach ($keys as $id => $key) {
            if (preg_match('/\A[0-9a-f]{8}-(?:[0-9a-f]{4}-){3}[0-9a-f]{12}\z/', (string) $id) !== 1
                || strlen($key) !== SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_KEYBYTES) {
                throw new InvalidArgumentException('Invalid Vault key ring.');
            }
        }
    }

    public function activeKeyId(): string
    {
        return $this->activeKeyId;
    }

    /** @return array{key_id: string, wrapped_dek: string} */
    public function wrap(#[SensitiveParameter] string $dek): array
    {
        if (strlen($dek) !== SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_KEYBYTES) {
            throw new InvalidArgumentException('Invalid data key length.');
        }

        $nonce = random_bytes(SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_NPUBBYTES);

        return [
            'key_id' => $this->activeKeyId,
            'wrapped_dek' => $nonce.sodium_crypto_aead_xchacha20poly1305_ietf_encrypt(
                $dek, $this->aad($this->activeKeyId), $nonce, $this->keys[$this->activeKeyId],
            ),
        ];
    }

    public function unwrap(int|string $keyId, #[SensitiveParameter] string $wrappedDek): string
    {
        $nonceBytes = SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_NPUBBYTES;
        $key = $this->keys[$keyId] ?? null;
        if ($key === null || strlen($wrappedDek) !== $nonceBytes + SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_ABYTES + 32) {
            throw new RuntimeException('Vault data key is unavailable.');
        }
        $dek = sodium_crypto_aead_xchacha20poly1305_ietf_decrypt(
            substr($wrappedDek, $nonceBytes), $this->aad((string) $keyId), substr($wrappedDek, 0, $nonceBytes), $key,
        );
        if ($dek === false) {
            throw new RuntimeException('Vault data key authentication failed.');
        }

        return $dek;
    }

    private function aad(string $keyId): string
    {
        return 'flexcrm-vault-dek:v1:'.$keyId;
    }

    public function __destruct()
    {
        foreach ($this->keys as &$key) {
            sodium_memzero($key);
        }
    }
}
