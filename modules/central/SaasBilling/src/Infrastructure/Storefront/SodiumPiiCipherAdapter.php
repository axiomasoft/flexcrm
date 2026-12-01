<?php

declare(strict_types=1);

namespace FlexCrm\Modules\SaasBilling\Infrastructure\Storefront;

use FlexCrm\Modules\SaasBilling\Contracts\PiiCipherPort;
use InvalidArgumentException;
use RuntimeException;
use SensitiveParameter;
use SodiumException;

final readonly class SodiumPiiCipherAdapter implements PiiCipherPort
{
    private string $cipherKey;
    private string $indexKey;

    public function __construct(#[SensitiveParameter] string $secret, string $environment)
    {
        if (!sodium_crypto_aead_aes256gcm_is_available() || strlen($secret) !== 32 || $environment === '') {
            throw new RuntimeException('Storefront PII encryption is unavailable.');
        }

        $this->cipherKey = hash_hkdf('sha256', $secret, 32, 'flexcrm/storefront/pii/v1', $environment);
        $this->indexKey = hash_hkdf('sha256', $secret, 32, 'flexcrm/storefront/blind-index/v1', $environment);
    }

    public function encrypt(#[SensitiveParameter] string $plaintext, string $orderId, string $sellerRef): string
    {
        $nonce = random_bytes(SODIUM_CRYPTO_AEAD_AES256GCM_NPUBBYTES);

        return base64_encode($nonce.sodium_crypto_aead_aes256gcm_encrypt(
            $plaintext, self::aad($orderId, $sellerRef), $nonce, $this->cipherKey,
        ));
    }

    public function decrypt(string $ciphertext, string $orderId, string $sellerRef): string
    {
        $bytes = base64_decode($ciphertext, true);
        $offset = SODIUM_CRYPTO_AEAD_AES256GCM_NPUBBYTES;
        if ($bytes === false || strlen($bytes) < $offset + SODIUM_CRYPTO_AEAD_AES256GCM_ABYTES) {
            throw new RuntimeException('Invalid storefront PII envelope.');
        }

        try {
            $plaintext = sodium_crypto_aead_aes256gcm_decrypt(
                substr($bytes, $offset), self::aad($orderId, $sellerRef), substr($bytes, 0, $offset), $this->cipherKey,
            );
        } catch (SodiumException) {
            $plaintext = false;
        }

        return $plaintext === false ? throw new RuntimeException('Storefront PII authentication failed.') : $plaintext;
    }

    public function blindIndex(string $field, #[SensitiveParameter] string $value): string
    {
        $normalized = match ($field) {
            'email' => strtolower(trim($value)),
            'phone' => preg_match('/\A\+[1-9][0-9]{7,14}\z/', $value) === 1
                ? $value : throw new InvalidArgumentException('Invalid buyer phone format.'),
            default => throw new InvalidArgumentException('Unsupported buyer index.'),
        };

        return hash_hmac('sha256', $field."\0".$normalized, $this->indexKey);
    }

    private static function aad(string $orderId, string $sellerRef): string
    {
        return json_encode(['flexcrm/storefront/pii/v1', $orderId, $sellerRef], JSON_THROW_ON_ERROR);
    }
}
