<?php

declare(strict_types=1);

namespace FlexCrm\Modules\GlobalIdentity\Infrastructure;

use FlexChassis\Runtime\FileSecrets;
use FlexCrm\Modules\GlobalIdentity\Contracts\SigningKeys;
use RuntimeException;

final readonly class MountedSigningKeys implements SigningKeys
{
    public function __construct(private FileSecrets $secrets) {}

    public function signingKey(): array
    {
        $bytes = SODIUM_CRYPTO_SIGN_SEEDBYTES;

        return $this->secrets->key('signing.json', $bytes, maximumBytes: $bytes);
    }

    public function publicKey(string $kid): ?string
    {
        $bytes = SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES;
        $ring = json_decode($this->secrets->read('verification.json'), true, flags: JSON_THROW_ON_ERROR);
        $keys = $ring['keys'] ?? null;
        if (!is_array($keys) || $keys === []) {
            throw new RuntimeException('Invalid Ed25519 verification key ring.');
        }
        if (!array_key_exists($kid, $keys)) {
            return null;
        }
        $value = $keys[$kid];
        $key = is_string($value) ? base64_decode($value, true) : false;
        if ($key === false || strlen($key) !== $bytes) {
            throw new RuntimeException('Invalid Ed25519 verification key.');
        }

        return $key;
    }
}
