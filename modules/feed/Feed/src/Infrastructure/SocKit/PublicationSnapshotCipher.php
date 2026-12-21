<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Feed\Infrastructure\SocKit;

use FlexChassis\Kernel\Problem\{DomainProblem, ProblemCategory};
use RuntimeException;

/**
 * Versioned AEAD cipher for feed.publication_intents.payload_ciphertext.
 *
 * Binds account_id, origin_company_id, target scope (company or holding),
 * actor_id, idempotency_key, canonical post_id, and input_digest into AAD.
 */
final readonly class PublicationSnapshotCipher
{
    public const int MAX_CIPHERTEXT_BYTES = 262144;
    private const string CIPHER = 'aes-256-gcm';
    private const int IV_BYTES = 12;
    private const int TAG_BYTES = 16;

    /** @param array<string,string> $keyring */
    public function __construct(
        private string $activeVersion = 'v1',
        private array $keyring = [],
    ) {}

    public static function fromEnvironment(): self
    {
        $version = (string) (getenv('FEED_PUBLICATION_KEY_VERSION') ?: 'v1');
        $rawKey = getenv('FEED_PUBLICATION_KEY') ?: getenv('APP_KEY') ?: 'flexcrm-feed-publication-dev-key';
        if (str_starts_with($rawKey, 'base64:')) {
            $decoded = base64_decode(substr($rawKey, 7), true);
            $key = $decoded !== false ? $decoded : $rawKey;
        } else {
            $key = $rawKey;
        }

        return new self($version, [$version => hash('sha256', $key, true)]);
    }

    /**
     * @param array<string,mixed> $payload
     * @return array{ciphertext:string,key_version:string}
     */
    public function encrypt(
        array $payload,
        string $accountId,
        string $originCompanyId,
        ?string $companyId,
        string $actorId,
        string $idempotencyKey,
        string $postId,
        string $inputDigestHex,
    ): array {
        $key = $this->resolveKey($this->activeVersion);
        $plaintext = json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $aad = $this->buildAad($accountId, $originCompanyId, $companyId, $actorId, $idempotencyKey, $postId, $inputDigestHex);
        $iv = random_bytes(self::IV_BYTES);
        $tag = '';
        $encrypted = openssl_encrypt($plaintext, self::CIPHER, $key, OPENSSL_RAW_DATA, $iv, $tag, $aad, self::TAG_BYTES);
        if (!is_string($encrypted) || strlen($tag) !== self::TAG_BYTES) {
            throw new RuntimeException('Failed to encrypt publication intent snapshot.');
        }

        $blob = $iv.$tag.$encrypted;
        if (strlen($blob) > self::MAX_CIPHERTEXT_BYTES) {
            throw new DomainProblem(ProblemCategory::Validation, 'feed.payload_too_large', 'Publication payload exceeds 256 KiB limit.');
        }

        return [
            'ciphertext' => $blob,
            'key_version' => $this->activeVersion,
        ];
    }

    /**
     * @return array<string,mixed>
     */
    public function decrypt(
        string $ciphertext,
        string $keyVersion,
        string $accountId,
        string $originCompanyId,
        ?string $companyId,
        string $actorId,
        string $idempotencyKey,
        string $postId,
        string $inputDigestHex,
    ): array {
        if (strlen($ciphertext) <= self::IV_BYTES + self::TAG_BYTES) {
            throw new DomainProblem(ProblemCategory::Conflict, 'feed.invalid_snapshot', 'Publication snapshot is corrupted.');
        }

        $key = $this->resolveKey($keyVersion);
        $iv = substr($ciphertext, 0, self::IV_BYTES);
        $tag = substr($ciphertext, self::IV_BYTES, self::TAG_BYTES);
        $encrypted = substr($ciphertext, self::IV_BYTES + self::TAG_BYTES);
        $aad = $this->buildAad($accountId, $originCompanyId, $companyId, $actorId, $idempotencyKey, $postId, $inputDigestHex);

        $plaintext = openssl_decrypt($encrypted, self::CIPHER, $key, OPENSSL_RAW_DATA, $iv, $tag, $aad);
        if (!is_string($plaintext)) {
            throw new DomainProblem(ProblemCategory::Conflict, 'feed.snapshot_auth_failed', 'Publication snapshot AAD verification failed.');
        }

        $decoded = json_decode($plaintext, true, 64, JSON_THROW_ON_ERROR);
        if (!is_array($decoded)) {
            throw new DomainProblem(ProblemCategory::Conflict, 'feed.invalid_snapshot', 'Publication snapshot payload is not an object.');
        }

        return $decoded;
    }

    private function buildAad(
        string $accountId,
        string $originCompanyId,
        ?string $companyId,
        string $actorId,
        string $idempotencyKey,
        string $postId,
        string $inputDigestHex,
    ): string {
        return implode('|', [
            'feed.publication_intent.v1',
            $accountId,
            $originCompanyId,
            $companyId ?? 'holding',
            $actorId,
            $idempotencyKey,
            $postId,
            strtolower($inputDigestHex),
        ]);
    }

    private function resolveKey(string $version): string
    {
        if (isset($this->keyring[$version])) {
            return $this->keyring[$version];
        }

        throw new RuntimeException("Publication snapshot key version '{$version}' is not configured.");
    }
}
