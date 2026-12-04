<?php

declare(strict_types=1);

namespace FlexCrm\Modules\VerticalHost\Infrastructure\ExternalApps;

use Closure;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Problem\ProblemCategory;
use SensitiveParameter;

/**
 * Standard Webhooks 1.0 verifier with:
 * - 5-minute timestamp tolerance (`|now - ts| > 300s` -> `401 webhook.timestamp_out_of_window`),
 * - XChaCha20-Poly1305 PAE decryption of `webhook_secret_enc` and dual-window `webhook_prev_secret_enc`,
 * - Redis replay-fence (`S01`) over `(installed_app_id, webhook-id)` with 360s TTL (`409 webhook.replay_detected`).
 */
final readonly class StandardWebhooksVerifier
{
    public const int MAX_TIMESTAMP_DRIFT_SECONDS = 300;
    public const int REPLAY_FENCE_TTL_SECONDS = 360;

    /**
     * @param ?Closure(string, int): bool $replayFenceClaimer `(string $redisKey, int $ttlSeconds): bool` (true if newly claimed, false on replay)
     */
    public function __construct(
        private ?Closure $replayFenceClaimer = null,
    ) {}

    /**
     * Verifies an incoming Standard Webhooks 1.0 request against XChaCha20-Poly1305 PAE encrypted secrets.
     *
     * @param array<string, string> $headers
     * @return array{
     *   verified: true,
     *   webhook_id: string,
     *   webhook_timestamp: int,
     *   matched_key_slot: string,
     *   matched_kid: string
     * }
     */
    #[\NoDiscard]
    public function verifyWithEncryptedSecrets(
        array $headers,
        string $rawBody,
        string $accountId,
        string $installedAppId,
        #[SensitiveParameter]
        string $masterKey,
        #[SensitiveParameter]
        string $webhookSecretEnc,
        string $webhookSecretKid,
        #[SensitiveParameter]
        ?string $webhookPrevSecretEnc = null,
        ?string $webhookPrevSecretKid = null,
        ?int $rotationWindowExpiresAtUnix = null,
        ?int $nowUnix = null,
    ): array {
        $currentUnix = $nowUnix ?? time();
        $currentPlain = $this->decryptSecret(
            encryptedBytes: $webhookSecretEnc,
            masterKey: $masterKey,
            accountId: $accountId,
            installedAppId: $installedAppId,
            webhookSecretKid: $webhookSecretKid,
        );

        $prevPlain = null;
        $prevWindowOpen = $webhookPrevSecretEnc !== null
            && $webhookPrevSecretEnc !== ''
            && ($rotationWindowExpiresAtUnix === null || $currentUnix <= $rotationWindowExpiresAtUnix);

        if ($prevWindowOpen && $webhookPrevSecretEnc !== null) {
            $prevPlain = $this->decryptSecret(
                encryptedBytes: $webhookPrevSecretEnc,
                masterKey: $masterKey,
                accountId: $accountId,
                installedAppId: $installedAppId,
                webhookSecretKid: $webhookPrevSecretKid ?? $webhookSecretKid,
            );
        }

        return $this->verify(
            headers: $headers,
            rawBody: $rawBody,
            installedAppId: $installedAppId,
            currentRawSecret: $currentPlain,
            currentKid: $webhookSecretKid,
            previousRawSecret: $prevPlain,
            previousKid: $webhookPrevSecretKid ?? $webhookSecretKid,
            rotationWindowOpen: $prevWindowOpen,
            nowUnix: $currentUnix,
        );
    }

    /**
     * Verifies Standard Webhooks 1.0 headers using raw secrets with dual-window & replay-fence enforcement.
     *
     * @param array<string, string> $headers
     * @return array{
     *   verified: true,
     *   webhook_id: string,
     *   webhook_timestamp: int,
     *   matched_key_slot: string,
     *   matched_kid: string
     * }
     */
    #[\NoDiscard]
    public function verify(
        array $headers,
        string $rawBody,
        string $installedAppId,
        #[SensitiveParameter]
        string $currentRawSecret,
        string $currentKid,
        #[SensitiveParameter]
        ?string $previousRawSecret = null,
        ?string $previousKid = null,
        bool $rotationWindowOpen = true,
        ?int $nowUnix = null,
    ): array {
        $normalized = $this->normalizeHeaders($headers);
        $webhookId = trim($normalized['webhook-id'] ?? '');
        $timestampRaw = trim($normalized['webhook-timestamp'] ?? '');
        $signatureHeader = trim($normalized['webhook-signature'] ?? '');

        if ($webhookId === '' || $timestampRaw === '' || $signatureHeader === '') {
            throw new DomainProblem(
                category: ProblemCategory::Authentication,
                errorCode: 'webhook.missing_headers',
                detail: 'Missing required Standard Webhooks 1.0 headers (webhook-id, webhook-timestamp, webhook-signature).',
                httpStatusOverride: 401,
            );
        }

        if (preg_match('/\A[1-9][0-9]{0,12}\z/', $timestampRaw) !== 1) {
            throw new DomainProblem(
                category: ProblemCategory::Authentication,
                errorCode: 'webhook.invalid_timestamp',
                detail: 'Invalid Standard Webhooks webhook-timestamp format.',
                httpStatusOverride: 401,
            );
        }

        $timestamp = (int) $timestampRaw;
        $currentUnix = $nowUnix ?? time();

        if (abs($currentUnix - $timestamp) > self::MAX_TIMESTAMP_DRIFT_SECONDS) {
            throw new DomainProblem(
                category: ProblemCategory::Authentication,
                errorCode: 'webhook.timestamp_out_of_window',
                detail: sprintf('Webhook timestamp drift exceeds %ds tolerance window.', self::MAX_TIMESTAMP_DRIFT_SECONDS),
                context: ['webhook_id' => $webhookId, 'webhook_timestamp' => $timestamp, 'now_unix' => $currentUnix],
                httpStatusOverride: 401,
            );
        }

        $signedContent = sprintf('%s.%d.%s', $webhookId, $timestamp, $rawBody);
        $candidateSignatures = $this->parseV1Signatures($signatureHeader);
        if ($candidateSignatures === []) {
            throw new DomainProblem(
                category: ProblemCategory::Authentication,
                errorCode: 'webhook.invalid_signature',
                detail: 'No valid v1 Standard Webhooks signature found.',
                httpStatusOverride: 401,
            );
        }

        $matchedSlot = null;
        $matchedKid = null;

        $expectedCurrent = base64_encode(hash_hmac('sha256', $signedContent, $currentRawSecret, true));
        foreach ($candidateSignatures as $candidate) {
            if (hash_equals($expectedCurrent, $candidate)) {
                $matchedSlot = 'current';
                $matchedKid = $currentKid;
                break;
            }
        }

        if ($matchedSlot === null && $rotationWindowOpen && $previousRawSecret !== null && $previousRawSecret !== '') {
            $expectedPrev = base64_encode(hash_hmac('sha256', $signedContent, $previousRawSecret, true));
            foreach ($candidateSignatures as $candidate) {
                if (hash_equals($expectedPrev, $candidate)) {
                    $matchedSlot = 'previous';
                    $matchedKid = $previousKid ?? $currentKid;
                    break;
                }
            }
        }

        if ($matchedSlot === null || $matchedKid === null) {
            throw new DomainProblem(
                category: ProblemCategory::Authentication,
                errorCode: 'webhook.invalid_signature',
                detail: 'Standard Webhooks HMAC-SHA256 signature verification failed.',
                context: ['webhook_id' => $webhookId],
                httpStatusOverride: 401,
            );
        }

        if ($this->replayFenceClaimer !== null) {
            $redisKey = self::replayFenceRedisKey($installedAppId, $webhookId);
            $claimed = ($this->replayFenceClaimer)($redisKey, self::REPLAY_FENCE_TTL_SECONDS);
            if (! $claimed) {
                throw new DomainProblem(
                    category: ProblemCategory::Conflict,
                    errorCode: 'webhook.replay_detected',
                    detail: sprintf('Duplicate webhook-id "%s" rejected by S01 replay fence.', $webhookId),
                    context: ['installed_app_id' => $installedAppId, 'webhook_id' => $webhookId],
                    httpStatusOverride: 409,
                );
            }
        }

        return [
            'verified' => true,
            'webhook_id' => $webhookId,
            'webhook_timestamp' => $timestamp,
            'matched_key_slot' => $matchedSlot,
            'matched_kid' => $matchedKid,
        ];
    }

    /**
     * Decrypts XChaCha20-Poly1305 PAE encrypted webhook secret.
     */
    #[\NoDiscard]
    public function decryptSecret(
        #[SensitiveParameter]
        string $encryptedBytes,
        #[SensitiveParameter]
        string $masterKey,
        string $accountId,
        string $installedAppId,
        string $webhookSecretKid,
    ): string {
        $raw = $encryptedBytes;
        if (str_starts_with($raw, '\\x')) {
            $decoded = hex2bin(substr($raw, 2));
            if ($decoded === false) {
                throw new DomainProblem(
                    category: ProblemCategory::Authentication,
                    errorCode: 'webhook.secret_decryption_failed',
                    detail: 'Malformed hex bytea payload for encrypted webhook secret.',
                    httpStatusOverride: 401,
                );
            }
            $raw = $decoded;
        }

        $minLength = SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_NPUBBYTES
            + SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_ABYTES;

        if (strlen($raw) <= $minLength || strlen($masterKey) !== SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_KEYBYTES) {
            throw new DomainProblem(
                category: ProblemCategory::Authentication,
                errorCode: 'webhook.secret_decryption_failed',
                detail: 'Invalid ciphertext or master key length for XChaCha20-Poly1305.',
                httpStatusOverride: 401,
            );
        }

        $nonce = substr($raw, 0, SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_NPUBBYTES);
        $ciphertext = substr($raw, SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_NPUBBYTES);
        $aad = StandardWebhooksSigner::encodePae([$accountId, $installedAppId, $webhookSecretKid]);

        $plaintext = sodium_crypto_aead_xchacha20poly1305_ietf_decrypt($ciphertext, $aad, $nonce, $masterKey);
        if (! is_string($plaintext) || $plaintext === '') {
            throw new DomainProblem(
                category: ProblemCategory::Authentication,
                errorCode: 'webhook.secret_decryption_failed',
                detail: 'XChaCha20-Poly1305 PAE authentication failed for webhook secret.',
                httpStatusOverride: 401,
            );
        }

        return $plaintext;
    }

    #[\NoDiscard]
    public static function replayFenceRedisKey(string $installedAppId, string $webhookId): string
    {
        return sprintf('{webhook:%s}:replay:%s', $installedAppId, $webhookId);
    }

    /**
     * @param array<string, string> $headers
     * @return array<string, string>
     */
    private function normalizeHeaders(array $headers): array
    {
        $out = [];
        foreach ($headers as $k => $v) {
            $out[strtolower($k)] = $v;
        }

        return $out;
    }

    /**
     * @return list<string>
     */
    private function parseV1Signatures(string $header): array
    {
        $tokens = preg_split('/\s+/', trim($header)) ?: [];
        $out = [];
        foreach ($tokens as $token) {
            if (str_starts_with($token, 'v1,')) {
                $sig = substr($token, 3);
                if ($sig !== '') {
                    $out[] = $sig;
                }
            }
        }

        return $out;
    }
}
