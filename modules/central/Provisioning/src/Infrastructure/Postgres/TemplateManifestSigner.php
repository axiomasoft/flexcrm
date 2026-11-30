<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Provisioning\Infrastructure\Postgres;

use InvalidArgumentException;

final readonly class TemplateManifestSigner
{
    public function __construct(private SchemaDigestCalculator $digest = new SchemaDigestCalculator()) {}

    /**
     * @param  array<string, mixed>  $payload
     * @param  array{key_id: string, secret_key_base64url: string}|null  $signingKey
     * @return array<string, mixed>
     */
    public function build(array $payload, #[\SensitiveParameter] ?array $signingKey): array
    {
        $encodedPayload = $this->digest->encodeSortedJson($payload);
        $manifest = [
            'payload' => $payload,
            'digest' => hash('sha256', $encodedPayload),
        ];

        if ($signingKey !== null) {
            $secret = base64_decode(strtr($signingKey['secret_key_base64url'], '-_', '+/'), strict: true);
            if (!is_string($secret) || strlen($secret) !== SODIUM_CRYPTO_SIGN_SECRETKEYBYTES) {
                if (is_string($secret)) {
                    sodium_memzero($secret);
                }
                throw new InvalidArgumentException('Invalid Ed25519 signing secret key.');
            }
            try {
                $signature = sodium_crypto_sign_detached("tenant-template-manifest/v1\0".$encodedPayload, $secret);
            } finally {
                sodium_memzero($secret);
            }
            $manifest['trusted_key_id'] = $signingKey['key_id'];
            $manifest['signature'] = rtrim(strtr(base64_encode($signature), '+/', '-_'), '=');
        }

        return $manifest;
    }
}
