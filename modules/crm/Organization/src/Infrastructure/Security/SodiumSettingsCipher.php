<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Organization\Infrastructure\Security;

use FlexChassis\Kernel\Problem\DomainProblem;
use FlexCrm\Modules\Organization\Domain\Problems\OrganizationProblems;
use FlexChassis\Kernel\Money\ZeroFloatAssertion;
use FlexChassis\Wire\Jcs\JcsCanonicalizer;
use FlexCrm\Modules\Organization\Application\Ports\SettingsCipher;
use InvalidArgumentException;
use RuntimeException;
use SodiumException;

final readonly class SodiumSettingsCipher implements SettingsCipher
{
    private const string FORMAT = 'xchacha20poly1305-ietf-v1';

    /**
     * @param  array<string, string>  $keysById  Map of key_id => raw 32-byte key (or base64: prefixed)
     */
    public function __construct(
        private array $keysById,
        private string $activeKeyId,
        private JcsCanonicalizer $jcs = new JcsCanonicalizer(),
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function encrypt(
        mixed $plaintextValue,
        string $accountId,
        string $scopeLevel,
        ?string $companyId,
        ?string $userId,
        string $settingKey,
    ): array {
        $key = $this->resolveKey($this->activeKeyId);

        try {
            ZeroFloatAssertion::assertNoFloatsRecursive($plaintextValue, 'setting_value');
            $rawJson = json_encode($plaintextValue, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
            $canonical = $this->jcs->canonicalize($rawJson, zeroFloat: true);
        } catch (InvalidArgumentException $e) {
            throw OrganizationProblems::validationFailed($e->getMessage(), previous: $e);
        }

        $nonce = random_bytes(SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_NPUBBYTES);
        $aad = $this->buildAad($accountId, $scopeLevel, $companyId, $userId, $settingKey);
        $ciphertext = sodium_crypto_aead_xchacha20poly1305_ietf_encrypt($canonical, $aad, $nonce, $key);

        return [
            '_aead' => self::FORMAT,
            'kid' => $this->activeKeyId,
            'nonce' => base64_encode($nonce),
            'ciphertext' => base64_encode($ciphertext),
        ];
    }

    /**
     * @param  array<string, mixed>  $envelope
     */
    public function decrypt(
        array $envelope,
        string $accountId,
        string $scopeLevel,
        ?string $companyId,
        ?string $userId,
        string $settingKey,
    ): mixed {
        $format = $envelope['_aead'] ?? null;
        $keyId = $envelope['kid'] ?? null;
        $nonceB64 = $envelope['nonce'] ?? null;
        $ctB64 = $envelope['ciphertext'] ?? null;

        if ($format !== self::FORMAT || !is_string($keyId) || !is_string($nonceB64) || !is_string($ctB64)) {
            throw OrganizationProblems::validationFailed('Invalid encrypted setting envelope.');
        }

        $nonce = base64_decode($nonceB64, strict: true);
        $ciphertext = base64_decode($ctB64, strict: true);
        if (!is_string($nonce) || strlen($nonce) !== SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_NPUBBYTES || !is_string($ciphertext)) {
            throw OrganizationProblems::validationFailed('Malformed AEAD nonce or ciphertext in org_settings.');
        }

        $key = $this->resolveKey($keyId);
        $aad = $this->buildAad($accountId, $scopeLevel, $companyId, $userId, $settingKey);

        try {
            $plaintext = sodium_crypto_aead_xchacha20poly1305_ietf_decrypt($ciphertext, $aad, $nonce, $key);
        } catch (SodiumException $e) {
            throw OrganizationProblems::validationFailed('Failed to authenticate encrypted setting payload.', previous: $e);
        }

        if ($plaintext === false) {
            throw OrganizationProblems::validationFailed('Failed to authenticate encrypted setting payload.');
        }

        return json_decode($plaintext, true, 512, JSON_THROW_ON_ERROR);
    }

    private function buildAad(
        string $accountId,
        string $scopeLevel,
        ?string $companyId,
        ?string $userId,
        string $settingKey,
    ): string {
        return json_encode(
            [$accountId, $scopeLevel, $companyId ?? '', $userId ?? '', $settingKey],
            JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE,
        );
    }

    private function resolveKey(string $keyId): string
    {
        $raw = $this->keysById[$keyId] ?? null;
        if (!is_string($raw) || $raw === '') {
            throw new RuntimeException(sprintf('Settings AEAD key "%s" is not configured.', $keyId));
        }

        $key = str_starts_with($raw, 'base64:')
            ? base64_decode(substr($raw, 7), strict: true)
            : $raw;

        if (!is_string($key) || strlen($key) !== SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_KEYBYTES) {
            throw new RuntimeException(sprintf('Settings AEAD key "%s" must be exactly 32 bytes.', $keyId));
        }

        return $key;
    }
}
