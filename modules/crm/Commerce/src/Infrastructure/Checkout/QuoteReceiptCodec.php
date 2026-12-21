<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Commerce\Infrastructure\Checkout;

use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Problem\ProblemCategory;

/**
 * Authenticated versioned AES-256-GCM codec for:
 * - Public cart quote tokens (`quote` / `quoteRef`)
 * - Opaque delivery destination references (`destinationRef`)
 * - Opaque public order receipts (`receipt`)
 *
 * Always verifies cryptographic authenticity and AAD binding before inspecting claims.
 */
final readonly class QuoteReceiptCodec
{
    private const string CIPHER = 'aes-256-gcm';
    private const int IV_LENGTH = 12;
    private const int TAG_LENGTH = 16;

    /** @var array<string, string> */
    private array $keys;
    private string $activeKeyVersion;

    /**
     * @param array<string, string> $keys Map of keyVersion => raw/hex/utf8 secret (derived to 32 bytes via SHA-256)
     */
    public function __construct(array $keys = [], string $activeKeyVersion = 'v1')
    {
        if ($keys === []) {
            $envKey = getenv('FLEXCRM_COMMERCE_QUOTE_KEY');
            $keys = ['v1' => is_string($envKey) && $envKey !== '' ? $envKey : 'flexcrm-commerce-quote-default-v1-key'];
        }
        $this->keys = $keys;
        $this->activeKeyVersion = isset($keys[$activeKeyVersion]) ? $activeKeyVersion : (string) array_key_first($keys);
    }

    /**
     * @param array<string, mixed> $claims
     */
    public function encodeQuote(array $claims, string $aadContext, ?string $keyVersion = null): string
    {
        return $this->seal('quote', $claims, $aadContext, $keyVersion);
    }

    /**
     * @return array<string, mixed>
     */
    public function decodeQuote(string $token, string $aadContext, bool $allowExpired = false, ?int $nowTs = null): array
    {
        $claims = $this->unseal('quote', $token, $aadContext, 'commerce.quote_token_invalid');
        if (!$allowExpired) {
            $expiresAt = $claims['expiresAt'] ?? null;
            $now = $nowTs ?? time();
            if (!is_string($expiresAt) || strtotime($expiresAt) === false || strtotime($expiresAt) <= $now) {
                throw new DomainProblem(ProblemCategory::Conflict, 'commerce.quote_expired', 'Quote has expired; request a new quote.');
            }
        }

        return $claims;
    }

    /**
     * @param array<string, mixed> $claims
     */
    public function encodeDestinationRef(array $claims, string $aadContext, ?string $keyVersion = null): string
    {
        return $this->seal('dest', $claims, $aadContext, $keyVersion);
    }

    /**
     * @return array<string, mixed>
     */
    public function decodeDestinationRef(string $token, string $aadContext): array
    {
        return $this->unseal('dest', $token, $aadContext, 'commerce.destination_ref_invalid');
    }

    /**
     * @param array<string, mixed> $claims
     */
    public function encodeReceipt(array $claims, string $aadContext, ?string $keyVersion = null): string
    {
        return $this->seal('receipt', $claims, $aadContext, $keyVersion);
    }

    /**
     * @return array<string, mixed>
     */
    public function decodeReceipt(string $token, string $aadContext, ?int $nowTs = null): array
    {
        $claims = $this->unseal('receipt', $token, $aadContext, 'commerce.order_receipt_invalid');
        $expiresAt = $claims['expiresAt'] ?? null;
        $now = $nowTs ?? time();
        if (is_string($expiresAt) && strtotime($expiresAt) !== false && strtotime($expiresAt) <= $now) {
            throw new DomainProblem(ProblemCategory::NotFound, 'commerce.order_receipt_expired', 'Order receipt has expired.');
        }

        return $claims;
    }

    public static function buildAad(string $accountId, string $companyId, string $storeId, string $sessionHash): string
    {
        return implode('|', [
            strtolower($accountId),
            strtolower($companyId),
            strtolower($storeId),
            strtolower($sessionHash),
        ]);
    }

    /**
     * @param array<string, mixed> $claims
     */
    private function seal(string $purpose, array $claims, string $aadContext, ?string $keyVersion): string
    {
        $ver = $keyVersion ?? $this->activeKeyVersion;
        if (!isset($this->keys[$ver])) {
            throw new DomainProblem(ProblemCategory::Validation, 'commerce.quote_key_unknown', 'Unknown key version.');
        }

        $key = hash('sha256', $purpose.'|'.$ver.'|'.$this->keys[$ver], true);
        $iv = random_bytes(self::IV_LENGTH);
        $aad = $purpose.'|'.$ver.'|'.$aadContext;
        $plaintext = json_encode($claims, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        $tag = '';

        $ciphertext = openssl_encrypt($plaintext, self::CIPHER, $key, OPENSSL_RAW_DATA, $iv, $tag, $aad, self::TAG_LENGTH);
        if (!is_string($ciphertext) || strlen($tag) !== self::TAG_LENGTH) {
            throw new DomainProblem(ProblemCategory::Internal, 'commerce.token_seal_failed', 'Failed to seal authenticated token.');
        }

        return $ver.'.'.self::b64UrlEncode($iv.$tag.$ciphertext);
    }

    /**
     * @return array<string, mixed>
     */
    private function unseal(string $purpose, string $token, string $aadContext, string $errorCode): array
    {
        $dotPos = strpos($token, '.');
        if ($dotPos === false || $dotPos === 0) {
            throw new DomainProblem(ProblemCategory::Validation, $errorCode, 'Malformed authenticated token.');
        }
        $ver = substr($token, 0, $dotPos);
        $encoded = substr($token, $dotPos + 1);
        if (!isset($this->keys[$ver])) {
            throw new DomainProblem(ProblemCategory::Validation, $errorCode, 'Unknown token key version.');
        }

        $raw = self::b64UrlDecode($encoded);
        if ($raw === null || strlen($raw) <= self::IV_LENGTH + self::TAG_LENGTH) {
            throw new DomainProblem(ProblemCategory::Validation, $errorCode, 'Corrupted authenticated token.');
        }

        $iv = substr($raw, 0, self::IV_LENGTH);
        $tag = substr($raw, self::IV_LENGTH, self::TAG_LENGTH);
        $ciphertext = substr($raw, self::IV_LENGTH + self::TAG_LENGTH);

        $key = hash('sha256', $purpose.'|'.$ver.'|'.$this->keys[$ver], true);
        $aad = $purpose.'|'.$ver.'|'.$aadContext;

        $plaintext = openssl_decrypt($ciphertext, self::CIPHER, $key, OPENSSL_RAW_DATA, $iv, $tag, $aad);
        if (!is_string($plaintext)) {
            throw new DomainProblem(ProblemCategory::Authorization, $errorCode, 'Token authentication or scope binding failed.');
        }

        $decoded = json_decode($plaintext, true);
        if (!is_array($decoded)) {
            throw new DomainProblem(ProblemCategory::Validation, $errorCode, 'Invalid token payload.');
        }

        return $decoded;
    }

    private static function b64UrlEncode(string $bin): string
    {
        return rtrim(strtr(base64_encode($bin), '+/', '-_'), '=');
    }

    private static function b64UrlDecode(string $encoded): ?string
    {
        $padded = strtr($encoded, '-_', '+/');
        $rem = strlen($padded) % 4;
        if ($rem > 0) {
            $padded .= str_repeat('=', 4 - $rem);
        }
        $decoded = base64_decode($padded, true);

        return is_string($decoded) ? $decoded : null;
    }
}
