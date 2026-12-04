<?php

declare(strict_types=1);

namespace FlexCrm\Modules\VerticalHost\Infrastructure\ExternalApps;

use FlexChassis\Kernel\Json\JcsCanonicalizer;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Problem\ProblemCategory;
use SensitiveParameter;

/**
 * Standard Webhooks 1.0 signer (`webhook-id`, `webhook-timestamp`, `webhook-signature`)
 * and XChaCha20-Poly1305 PAE secret cipher (`S02` RFC 8785 JCS canonicalization).
 */
final readonly class StandardWebhooksSigner
{
    public const string SIGNATURE_VERSION = 'v1';

    public function __construct(
        private JcsCanonicalizer $canonicalizer = new JcsCanonicalizer(),
    ) {}

    /**
     * Signs a payload under Standard Webhooks 1.0 (`v1,<base64(HMAC-SHA256(secret, "{id}.{ts}.{raw_body}"))>`).
     *
     * @param array<string, mixed>|string $payload
     * @return array{
     *   webhook_id: string,
     *   webhook_timestamp: int,
     *   canonical_body: string,
     *   headers: array{webhook-id: string, webhook-timestamp: string, webhook-signature: string}
     * }
     */
    #[\NoDiscard]
    public function sign(
        string $webhookId,
        int $unixTimestamp,
        array|string $payload,
        #[SensitiveParameter]
        string $rawSecret,
        #[SensitiveParameter]
        ?string $previousRawSecret = null,
    ): array {
        if (trim($webhookId) === '') {
            throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'webhook.invalid_id',
                detail: 'Standard Webhooks webhook-id must be non-empty.',
            );
        }

        if ($unixTimestamp <= 0) {
            throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'webhook.invalid_timestamp',
                detail: 'Standard Webhooks webhook-timestamp must be a positive Unix epoch.',
            );
        }

        if ($rawSecret === '') {
            throw new DomainProblem(
                category: ProblemCategory::Configuration,
                errorCode: 'webhook.missing_signing_secret',
                detail: 'Standard Webhooks signing secret must not be empty.',
            );
        }

        $canonicalBody = is_string($payload)
            ? $this->canonicalizer->canonicalize($payload, true)
            : $this->canonicalizer->canonicalizeValue($payload, true);

        $signatures = [$this->computeSignatureToken($webhookId, $unixTimestamp, $canonicalBody, $rawSecret)];
        if ($previousRawSecret !== null && $previousRawSecret !== '') {
            $signatures[] = $this->computeSignatureToken($webhookId, $unixTimestamp, $canonicalBody, $previousRawSecret);
        }

        return [
            'webhook_id' => $webhookId,
            'webhook_timestamp' => $unixTimestamp,
            'canonical_body' => $canonicalBody,
            'headers' => [
                'webhook-id' => $webhookId,
                'webhook-timestamp' => (string) $unixTimestamp,
                'webhook-signature' => implode(' ', $signatures),
            ],
        ];
    }

    /**
     * Encrypts a raw webhook secret using XChaCha20-Poly1305 with canonical PAE AAD
     * over `(account_id, installed_app_id, webhook_secret_kid)`.
     */
    #[\NoDiscard]
    public function encryptSecret(
        #[SensitiveParameter]
        string $rawSecret,
        #[SensitiveParameter]
        string $masterKey,
        string $accountId,
        string $installedAppId,
        string $webhookSecretKid,
    ): string {
        if ($rawSecret === '') {
            throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'webhook.empty_secret',
                detail: 'Webhook secret to encrypt must not be empty.',
            );
        }

        if (strlen($masterKey) !== SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_KEYBYTES) {
            throw new DomainProblem(
                category: ProblemCategory::Configuration,
                errorCode: 'webhook.invalid_master_key',
                detail: 'XChaCha20-Poly1305 master key must be exactly 32 bytes.',
            );
        }

        if ($accountId === '' || $installedAppId === '' || $webhookSecretKid === '') {
            throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'webhook.invalid_aad_binding',
                detail: 'AAD binding requires non-empty account_id, installed_app_id, and webhook_secret_kid.',
            );
        }

        $nonce = random_bytes(SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_NPUBBYTES);
        $aad = self::encodePae([$accountId, $installedAppId, $webhookSecretKid]);
        $ciphertext = sodium_crypto_aead_xchacha20poly1305_ietf_encrypt($rawSecret, $aad, $nonce, $masterKey);

        return $nonce.$ciphertext;
    }

    /**
     * Pre-Authentication Encoding (PAE) preventing AAD delimiter ambiguity.
     *
     * @param list<string> $pieces
     */
    #[\NoDiscard]
    public static function encodePae(array $pieces): string
    {
        $out = pack('P', count($pieces));
        foreach ($pieces as $piece) {
            $out .= pack('P', strlen($piece)).$piece;
        }

        return $out;
    }

    private function computeSignatureToken(
        string $webhookId,
        int $unixTimestamp,
        string $rawBody,
        #[SensitiveParameter]
        string $rawSecret,
    ): string {
        $signedContent = sprintf('%s.%d.%s', $webhookId, $unixTimestamp, $rawBody);
        $mac = hash_hmac('sha256', $signedContent, $rawSecret, true);

        return self::SIGNATURE_VERSION.','.base64_encode($mac);
    }
}
