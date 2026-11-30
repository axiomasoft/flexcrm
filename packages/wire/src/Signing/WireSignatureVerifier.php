<?php

declare(strict_types=1);

namespace FlexChassis\Wire\Signing;

use FlexChassis\Wire\WireError;

final readonly class WireSignatureVerifier
{
    public const int MAX_SKEW_MS = 30_000;

    public function __construct(private KeyRingInterface $keys) {}

    public function verify(string $issuerCell, string $signature, string $signingString): void
    {
        if (preg_match('/\Av1;kid=('.WireKey::ID.');sig=([0-9a-f]{64})\z/', $signature, $matches) !== 1) {
            throw self::invalid();
        }
        $key = $this->keys->verificationKey($issuerCell, $matches[1]);
        if ($key === null || $key->id !== $matches[1] || !hash_equals($key->mac($signingString), $matches[2])) {
            throw self::invalid();
        }
    }

    public function verifyContext(WireContext $context, string $localCell, int $unixMs): void
    {
        if ($context->audienceCell !== $localCell) {
            throw new WireError('invalid_audience', 403, 'Wire context is addressed to another cell.');
        }
        if (abs($unixMs - $context->issuedAtUnixMs) > self::MAX_SKEW_MS) {
            throw new WireError('stale_context', 401, 'Wire context timestamp is outside the allowed clock skew.');
        }
    }

    private static function invalid(): WireError
    {
        return new WireError('invalid_signature', 401, 'Invalid or missing Wire signature.');
    }
}
