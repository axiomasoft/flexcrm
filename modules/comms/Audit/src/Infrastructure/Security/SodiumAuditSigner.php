<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Audit\Infrastructure\Security;

use FlexChassis\Runtime\ConnectionHygiene;
use FlexChassis\Runtime\FileSecrets;
use FlexCrm\Modules\Audit\Contracts\AuditSigner;
use RuntimeException;

final readonly class SodiumAuditSigner implements AuditSigner
{
    public function __construct(private FileSecrets $secrets, private ConnectionHygiene $hygiene) {}

    public function sign(string $payload): array
    {
        $this->hygiene->assertIdle();
        $key = $this->secrets->key('ed25519-signing.json', SODIUM_CRYPTO_SIGN_SECRETKEYBYTES,
            maximumBytes: SODIUM_CRYPTO_SIGN_SECRETKEYBYTES);
        try {
            return [
                'signing_key_id' => $key['kid'],
                'ed25519_signature' => bin2hex(sodium_crypto_sign_detached($payload, $key['key'])),
            ];
        } finally {
            sodium_memzero($key['key']);
        }
    }

    public function verify(string $keyId, string $payload, string $signature): bool
    {
        $this->hygiene->assertIdle();
        if (!preg_match('/\A[a-f0-9]{128}\z/', $signature)) {
            return false;
        }
        $key = $this->secrets->key('ed25519-verification.json', SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES,
            $keyId, SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES);
        if ($key['kid'] !== $keyId) {
            throw new RuntimeException('Audit verification key does not match the signed record.');
        }

        return sodium_crypto_sign_verify_detached(sodium_hex2bin($signature), $payload, $key['key']);
    }
}
