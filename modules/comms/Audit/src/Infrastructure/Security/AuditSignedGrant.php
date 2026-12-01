<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Audit\Infrastructure\Security;

use FlexChassis\Runtime\FileSecrets;
use FlexChassis\Wire\Jcs\JcsCanonicalizer;
use InvalidArgumentException;

final readonly class AuditSignedGrant
{
    public function __construct(private FileSecrets $secrets) {}

    public function verify(string $token, string $type, string $keyring, int $maxLifetime): array
    {
        if (strlen($token) > 16384 || preg_match('/\A([A-Za-z0-9_-]+)\.([A-Za-z0-9_-]+)\.([A-Za-z0-9_-]+)\z/', $token, $parts) !== 1) {
            throw new InvalidArgumentException('Invalid audit authority proof.');
        }
        $header = $this->decode($parts[1]);
        $kid = $header['kid'] ?? null;
        if (($header['alg'] ?? null) !== 'EdDSA' || ($header['typ'] ?? null) !== $type
            || !is_string($kid) || preg_match('/\A[A-Za-z0-9_-]{1,64}\z/', $kid) !== 1 || count($header) !== 3) {
            throw new InvalidArgumentException('Invalid audit authority proof header.');
        }
        $keys = json_decode($this->secrets->read($keyring), true, flags: JSON_THROW_ON_ERROR);
        $encodedKey = $keys['keys'][$kid] ?? null;
        $key = is_string($encodedKey) ? base64_decode($encodedKey, true) : false;
        $signature = sodium_base642bin($parts[3], SODIUM_BASE64_VARIANT_URLSAFE_NO_PADDING);
        if ($key === false || strlen($key) !== SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES
            || strlen($signature) !== SODIUM_CRYPTO_SIGN_BYTES
            || !sodium_crypto_sign_verify_detached($signature, $parts[1].'.'.$parts[2], $key)) {
            throw new InvalidArgumentException('Unverified audit authority proof.');
        }

        $claims = $this->decode($parts[2]);
        $now = time();
        if (($claims['aud'] ?? null) !== 'comms-audit' || !is_int($claims['iat'] ?? null)
            || !is_int($claims['exp'] ?? null) || $claims['iat'] > $now || $claims['exp'] <= $now
            || $claims['exp'] - $claims['iat'] > $maxLifetime) {
            throw new InvalidArgumentException('Expired or misaddressed audit authority proof.');
        }

        return $claims;
    }

    private function decode(string $encoded): array
    {
        $json = sodium_base642bin($encoded, SODIUM_BASE64_VARIANT_URLSAFE_NO_PADDING);
        if (!str_starts_with($json, '{') || (new JcsCanonicalizer())->canonicalize($json, zeroFloat: true) !== $json) {
            throw new InvalidArgumentException('Audit authority proof must contain a canonical JSON object.');
        }

        return json_decode($json, true, flags: JSON_THROW_ON_ERROR);
    }
}
