<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Entitlements\Infrastructure\Snapshot;

use Closure;
use DateTimeImmutable;
use DateTimeZone;
use FlexChassis\Runtime\FileSecrets;
use FlexChassis\Wire\Jcs\JcsCanonicalizer;
use FlexChassis\Wire\Jcs\JcsDigest;
use FlexChassis\Wire\Signing\WireContext;
use FlexCrm\Modules\Entitlements\Application\Snapshot\SignedSnapshot;
use FlexCrm\Modules\Entitlements\Application\Snapshot\SnapshotPolicy;
use InvalidArgumentException;
use RuntimeException;
use SensitiveParameter;

final readonly class Ed25519SnapshotSigner
{
    public const string DOMAIN = 'flexcrm:entitlement_snapshot:v1:';

    public function __construct(private JcsCanonicalizer $jcs) {}

    /**
     * Load one atomic keyring before Tx1. The database supplies the active key ID and public key.
     *
     * @return Closure(string, int, DateTimeImmutable, SnapshotPolicy): SignedSnapshot
     */
    public function prepare(FileSecrets $mount, string $keyId, string $publicKeyHex): Closure
    {
        $keyring = json_decode($this->jcs->canonicalize($mount->read('keys.json'), zeroFloat: true), false, flags: JSON_THROW_ON_ERROR);
        $encoded = $keyring->keys->{$keyId} ?? null;
        $seed = is_string($encoded) ? base64_decode($encoded, true) : false;
        if (($keyring->active ?? null) !== $keyId || $seed === false || strlen($seed) !== SODIUM_CRYPTO_SIGN_SEEDBYTES) {
            throw new RuntimeException('Configured entitlement signing key is unavailable.');
        }
        $pair = sodium_crypto_sign_seed_keypair($seed);
        sodium_memzero($seed);
        try {
            if (!hash_equals($publicKeyHex, bin2hex(sodium_crypto_sign_publickey($pair)))) {
                throw new RuntimeException('Mounted entitlement key does not match the key registry.');
            }
            $secret = sodium_crypto_sign_secretkey($pair);
        } finally {
            sodium_memzero($pair);
        }

        return function (string $accountId, int $epoch, DateTimeImmutable $now, SnapshotPolicy $policy) use ($keyId, &$secret): SignedSnapshot {
            if ($secret === null) {
                throw new RuntimeException('Prepared entitlement signing key was already consumed.');
            }
            try {
                return $this->sign($accountId, $epoch, $now, $policy, $keyId, $secret);
            } finally {
                sodium_memzero($secret);
            }
        };
    }

    public function sign(
        string $accountId, int $epoch, DateTimeImmutable $now, SnapshotPolicy $policy, string $keyId, #[SensitiveParameter] string $secret,
    ): SignedSnapshot {
        if (preg_match(WireContext::UUID_V7, $accountId) !== 1 || $epoch < 1 || $epoch > 9_007_199_254_740_991
            || preg_match('/\A[A-Za-z0-9][A-Za-z0-9._:-]{3,127}\z/', $keyId) !== 1
            || strlen($secret) !== SODIUM_CRYPTO_SIGN_SECRETKEYBYTES) {
            throw new InvalidArgumentException('Invalid entitlement snapshot signing input.');
        }
        $now = $now->setTimezone(new DateTimeZone('UTC'));
        $fields = $policy->fields();
        $payload = $this->jcs->canonicalize(json_encode($fields + [
            'schema_version' => 1,
            'account_id' => $accountId,
            'policy_epoch' => $epoch,
            'policy_digest' => $this->policyDigest($policy),
            'issued_at' => $now->format(DATE_ATOM),
            'expires_at' => $now->modify('+300 seconds')->format(DATE_ATOM),
            'read_stale_until' => $now->modify('+900 seconds')->format(DATE_ATOM),
            'signing_alg' => 'Ed25519',
            'key_id' => $keyId,
        ], JSON_THROW_ON_ERROR), zeroFloat: true);

        return new SignedSnapshot($payload, bin2hex(sodium_crypto_sign_detached(self::DOMAIN.$payload, $secret)));
    }

    public function policyDigest(SnapshotPolicy $policy): string
    {
        return JcsDigest::ofCanonical($this->jcs->canonicalize(json_encode($policy->fields(), JSON_THROW_ON_ERROR), zeroFloat: true))->value;
    }
}
