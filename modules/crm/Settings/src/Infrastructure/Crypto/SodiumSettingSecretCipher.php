<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Settings\Infrastructure\Crypto;

use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Problem\ProblemCategory;
use FlexCrm\Modules\Settings\Domain\Contracts\SettingSecretCipher;
use InvalidArgumentException;
use RuntimeException;
use SodiumException;

/**
 * XChaCha20-Poly1305 IETF AEAD cipher for secret settings (`ADR-N13`),
 * binding ciphertext via Pre-Authentication Encoding (PAE) to
 * `["flexcrm-setting-v1", $accountId, $settingKey, $scopeLevel, $scopeRef]`.
 *
 * @phpstan-import-type EncryptedSecretPayload from SettingSecretCipher
 */
final readonly class SodiumSettingSecretCipher implements SettingSecretCipher
{
    public const string DOMAIN_TAG = 'flexcrm-setting-v1';

    /** @var array<int, string> */
    private array $normalizedKeys;

    /**
     * @param array<int, string> $keysByVersion Map of key_version (>= 1) => 32-byte binary or "base64:..." key
     */
    public function __construct(
        #[\SensitiveParameter]
        array $keysByVersion,
        private int $activeKeyVersion = 1,
    ) {
        if ($this->activeKeyVersion < 1) {
            throw new InvalidArgumentException('Active key version must be >= 1.');
        }

        $normalized = [];
        foreach ($keysByVersion as $version => $rawKey) {
            if (! is_int($version) || $version < 1) {
                throw new InvalidArgumentException('Cipher key version map keys must be positive integers.');
            }
            $decoded = str_starts_with($rawKey, 'base64:')
                ? base64_decode(substr($rawKey, 7), true)
                : $rawKey;
            if (! is_string($decoded) || strlen($decoded) !== SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_KEYBYTES) {
                throw new InvalidArgumentException(sprintf(
                    'Secret setting AEAD key v%d must be exactly %d bytes.',
                    $version,
                    SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_KEYBYTES,
                ));
            }
            $normalized[$version] = $decoded;
        }

        if (! isset($normalized[$this->activeKeyVersion])) {
            throw new RuntimeException(sprintf(
                'Active secret setting AEAD key version %d is missing from keysByVersion.',
                $this->activeKeyVersion,
            ));
        }

        $this->normalizedKeys = $normalized;
    }

    /**
     * @return EncryptedSecretPayload
     */
    #[\NoDiscard]
    public function encrypt(
        #[\SensitiveParameter]
        string $plaintextJson,
        string $accountId,
        string $settingKey,
        string $scopeLevel,
        string $scopeRef,
    ): array {
        self::assertContextParts($accountId, $settingKey, $scopeLevel, $scopeRef);

        $key = $this->normalizedKeys[$this->activeKeyVersion];
        $nonce = random_bytes(SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_NPUBBYTES);
        $aad = self::encodePae([
            self::DOMAIN_TAG,
            $accountId,
            $settingKey,
            $scopeLevel,
            $scopeRef,
        ]);

        try {
            $ciphertext = sodium_crypto_aead_xchacha20poly1305_ietf_encrypt($plaintextJson, $aad, $nonce, $key);
        } catch (SodiumException $e) {
            throw new DomainProblem(
                category: ProblemCategory::Internal,
                errorCode: 'settings.secret_auth_failed',
                detail: 'Failed to encrypt setting secret.',
                context: ['setting_key' => $settingKey, 'scope_level' => $scopeLevel],
                previous: $e,
            );
        }

        return [
            'ciphertext' => $ciphertext,
            'nonce' => $nonce,
            'key_version' => $this->activeKeyVersion,
        ];
    }

    /**
     * @param array<string, mixed> $payload
     */
    #[\NoDiscard]
    public function decrypt(
        array $payload,
        string $accountId,
        string $settingKey,
        string $scopeLevel,
        string $scopeRef,
    ): string {
        self::assertContextParts($accountId, $settingKey, $scopeLevel, $scopeRef);

        $ciphertext = $payload['ciphertext'] ?? null;
        $nonce = $payload['nonce'] ?? null;
        $keyVersion = $payload['key_version'] ?? null;

        if (
            ! is_string($ciphertext)
            || $ciphertext === ''
            || ! is_string($nonce)
            || strlen($nonce) !== SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_NPUBBYTES
            || ! is_int($keyVersion)
            || ! isset($this->normalizedKeys[$keyVersion])
        ) {
            throw $this->authFailedProblem($settingKey, $scopeLevel);
        }

        $key = $this->normalizedKeys[$keyVersion];
        $aad = self::encodePae([
            self::DOMAIN_TAG,
            $accountId,
            $settingKey,
            $scopeLevel,
            $scopeRef,
        ]);

        try {
            $plaintext = sodium_crypto_aead_xchacha20poly1305_ietf_decrypt($ciphertext, $aad, $nonce, $key);
        } catch (SodiumException $e) {
            throw $this->authFailedProblem($settingKey, $scopeLevel, $e);
        }

        if ($plaintext === false) {
            throw $this->authFailedProblem($settingKey, $scopeLevel);
        }

        return $plaintext;
    }

    /**
     * Canonical Pre-Authentication Encoding (PAE):
     * `LE64(count(pieces)) || LE64(len(piece_0)) || piece_0 || ... || LE64(len(piece_{n-1})) || piece_{n-1}`.
     *
     * @param list<string> $pieces
     */
    #[\NoDiscard]
    public static function encodePae(array $pieces): string
    {
        $encoded = pack('P', count($pieces));
        foreach ($pieces as $piece) {
            $encoded .= pack('P', strlen($piece)).$piece;
        }

        return $encoded;
    }

    private static function assertContextParts(
        string $accountId,
        string $settingKey,
        string $scopeLevel,
        string $scopeRef,
    ): void {
        if ($accountId === '' || $settingKey === '' || $scopeLevel === '' || $scopeRef === '') {
            throw new InvalidArgumentException('PAE AAD components (accountId, settingKey, scopeLevel, scopeRef) must all be non-empty.');
        }
    }

    private function authFailedProblem(string $settingKey, string $scopeLevel, ?SodiumException $previous = null): DomainProblem
    {
        return new DomainProblem(
            category: ProblemCategory::Authorization,
            errorCode: 'settings.secret_auth_failed',
            detail: 'Secret setting authentication failed for the bound account, key, and scope.',
            context: [
                'setting_key' => $settingKey,
                'scope_level' => $scopeLevel,
            ],
            previous: $previous,
        );
    }
}
