<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Commerce\Infrastructure\Checkout;

use Closure;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Problem\ProblemCategory;
use Throwable;

/**
 * Custody-backed AES-256-GCM cipher for `commerce.checkout.place` sealed snapshots.
 *
 * Outer shape stored in `crm.operation_intents.payload`:
 * {format: "v1", keyVersion, sealed, sessionHash, storeId, releaseId, cartId, quoteDigest}
 *
 * AAD binds tenant (accountId), companyId, storeId, releaseId, sessionHash, requestDigest, and idemKey.
 * Enforces the 16 KiB PostgreSQL payload budget before order placement.
 */
final readonly class CheckoutSnapshotCipher
{
    private const string FORMAT = 'v1';
    private const string CIPHER = 'aes-256-gcm';
    private const int IV_LENGTH = 12;
    private const int TAG_LENGTH = 16;
    public const int MAX_PAYLOAD_BYTES = 16384;

    /** @var Closure(string): string */
    private Closure $custodyKeyResolver;
    private string $activeKeyVersion;

    /**
     * @param (Closure(string): string)|null $custodyKeyResolver Resolves a versioned secret from Custody
     */
    public function __construct(?Closure $custodyKeyResolver = null, string $activeKeyVersion = 'v1')
    {
        $this->activeKeyVersion = $activeKeyVersion;
        $this->custodyKeyResolver = $custodyKeyResolver ?? static function (string $version): string {
            $env = getenv('FLEXCRM_CUSTODY_CHECKOUT_KEY');
            $base = is_string($env) && $env !== '' ? $env : 'flexcrm-custody-checkout-default-key';

            return $version.'|'.$base;
        };
    }

    /**
     * @param array<string, mixed> $sensitiveSnapshot
     * @return array{
     *   format: string,
     *   keyVersion: string,
     *   sealed: string,
     *   sessionHash: string,
     *   storeId: string,
     *   releaseId: string,
     *   cartId: string,
     *   quoteDigest: string
     * }
     */
    public function seal(
        string $accountId,
        string $companyId,
        string $storeId,
        string $releaseId,
        string $sessionHash,
        string $cartId,
        string $quoteDigest,
        string $requestDigest,
        string $idemKey,
        array $sensitiveSnapshot,
    ): array {
        $keyMaterial = $this->resolveKey($this->activeKeyVersion);
        $key = hash('sha256', 'checkout-snapshot|'.$this->activeKeyVersion.'|'.$keyMaterial, true);
        $iv = random_bytes(self::IV_LENGTH);
        $aad = self::buildAad($accountId, $companyId, $storeId, $releaseId, $sessionHash, $requestDigest, $idemKey);
        $plaintext = json_encode($sensitiveSnapshot, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        $tag = '';

        $ciphertext = openssl_encrypt($plaintext, self::CIPHER, $key, OPENSSL_RAW_DATA, $iv, $tag, $aad, self::TAG_LENGTH);
        if (!is_string($ciphertext) || strlen($tag) !== self::TAG_LENGTH) {
            throw new DomainProblem(ProblemCategory::Internal, 'commerce.snapshot_seal_failed', 'Failed to seal checkout snapshot.');
        }

        $outer = [
            'format' => self::FORMAT,
            'keyVersion' => $this->activeKeyVersion,
            'sealed' => base64_encode($iv.$tag.$ciphertext),
            'sessionHash' => strtolower($sessionHash),
            'storeId' => strtolower($storeId),
            'releaseId' => strtolower($releaseId),
            'cartId' => strtolower($cartId),
            'quoteDigest' => strtolower($quoteDigest),
        ];

        $encodedOuter = json_encode($outer, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        if (strlen($encodedOuter) > self::MAX_PAYLOAD_BYTES) {
            throw new DomainProblem(ProblemCategory::Validation, 'commerce.checkout_snapshot_too_large', 'Checkout snapshot exceeds 16 KiB limit.');
        }

        return $outer;
    }

    /**
     * @param array<string, mixed> $outer
     * @return array<string, mixed>
     */
    public function unseal(
        string $accountId,
        string $companyId,
        string $requestDigest,
        string $idemKey,
        array $outer,
    ): array {
        if (($outer['format'] ?? null) !== self::FORMAT || !is_string($outer['keyVersion'] ?? null) || !is_string($outer['sealed'] ?? null)) {
            throw new DomainProblem(ProblemCategory::Validation, 'commerce.snapshot_invalid', 'Invalid sealed checkout snapshot format.');
        }

        $keyVersion = $outer['keyVersion'];
        $keyMaterial = $this->resolveKey($keyVersion);
        $key = hash('sha256', 'checkout-snapshot|'.$keyVersion.'|'.$keyMaterial, true);

        $raw = base64_decode($outer['sealed'], true);
        if (!is_string($raw) || strlen($raw) <= self::IV_LENGTH + self::TAG_LENGTH) {
            throw new DomainProblem(ProblemCategory::Validation, 'commerce.snapshot_invalid', 'Corrupted sealed checkout snapshot.');
        }

        $iv = substr($raw, 0, self::IV_LENGTH);
        $tag = substr($raw, self::IV_LENGTH, self::TAG_LENGTH);
        $ciphertext = substr($raw, self::IV_LENGTH + self::TAG_LENGTH);

        $aad = self::buildAad(
            $accountId,
            $companyId,
            (string) ($outer['storeId'] ?? ''),
            (string) ($outer['releaseId'] ?? ''),
            (string) ($outer['sessionHash'] ?? ''),
            $requestDigest,
            $idemKey,
        );

        $plaintext = openssl_decrypt($ciphertext, self::CIPHER, $key, OPENSSL_RAW_DATA, $iv, $tag, $aad);
        if (!is_string($plaintext)) {
            throw new DomainProblem(ProblemCategory::Authorization, 'commerce.snapshot_auth_failed', 'Checkout snapshot authentication failed.');
        }

        $decoded = json_decode($plaintext, true);
        if (!is_array($decoded)) {
            throw new DomainProblem(ProblemCategory::Validation, 'commerce.snapshot_invalid', 'Invalid decrypted checkout snapshot.');
        }

        return $decoded;
    }

    private function resolveKey(string $version): string
    {
        try {
            $material = ($this->custodyKeyResolver)($version);
        } catch (DomainProblem $e) {
            throw $e;
        } catch (Throwable $e) {
            throw new DomainProblem(ProblemCategory::Unavailable, 'commerce.custody_unavailable', 'Custody key service is temporarily unavailable.', previous: $e);
        }

        if ($material === '') {
            throw new DomainProblem(ProblemCategory::Unavailable, 'commerce.custody_unavailable', 'Custody returned empty key material.');
        }

        return $material;
    }

    private static function buildAad(
        string $accountId,
        string $companyId,
        string $storeId,
        string $releaseId,
        string $sessionHash,
        string $requestDigest,
        string $idemKey,
    ): string {
        return implode('|', [
            strtolower($accountId),
            strtolower($companyId),
            strtolower($storeId),
            strtolower($releaseId),
            strtolower($sessionHash),
            strtolower($requestDigest),
            $idemKey,
        ]);
    }
}
