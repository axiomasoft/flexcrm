<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Provisioning\Infrastructure;

use DateTimeImmutable;
use DateTimeZone;
use FlexChassis\Runtime\FileSecrets;
use FlexChassis\Wire\Jcs\JcsCanonicalizer;
use FlexChassis\Wire\Jcs\JcsDigest;
use RuntimeException;

/**
 * Signs v1 entitlement snapshots (`flexcrm:entitlement_snapshot:v1:`) directly from mounted
 * Ed25519 keys for tenant bootstrap and periodic snapshot renewal (`org.org_entitlement_cache`).
 */
final readonly class TenantEntitlementSnapshotSigner
{
    private const string DOMAIN = 'flexcrm:entitlement_snapshot:v1:';

    public function __construct(
        private ?string $keysDirectory = null,
        private JcsCanonicalizer $jcs = new JcsCanonicalizer(),
    ) {}

    /**
     * @return array{
     *     payload: string,
     *     key_id: string,
     *     signature: string,
     *     issued_at: string,
     *     expires_at: string,
     *     stale_until: string
     * }
     */
    public function sign(
        string $accountId,
        int $policyEpoch,
        string $orgMode,
        string $planVersion,
        ?DateTimeImmutable $now = null,
    ): array {
        $dir = $this->keysDirectory ?? (getenv('TARIFFLER_ED25519_KEYS_DIR') ?: '/run/secrets/central/tariffler-ed25519');
        $secrets = new FileSecrets($dir);
        ['kid' => $keyId, 'key' => $seed] = $secrets->key('keys.json', SODIUM_CRYPTO_SIGN_SEEDBYTES, maximumBytes: SODIUM_CRYPTO_SIGN_SEEDBYTES);

        $pair = null;
        try {
            $pair = sodium_crypto_sign_seed_keypair($seed);
            $secret = sodium_crypto_sign_secretkey($pair);
        } finally {
            sodium_memzero($seed);
            if (is_string($pair)) {
                sodium_memzero($pair);
            }
        }

        $utcNow = ($now ?? new DateTimeImmutable('now', new DateTimeZone('UTC')))->setTimezone(new DateTimeZone('UTC'));
        $issuedAt = $utcNow->format(DATE_ATOM);
        $expiresAt = $utcNow->modify('+300 seconds')->format(DATE_ATOM);
        $readStaleUntil = $utcNow->modify('+900 seconds')->format(DATE_ATOM);

        $policyFields = [
            'account_billing_state' => 'active',
            'grace_state' => 'none',
            'org_mode' => $orgMode === 'holding' ? 'holding' : 'single',
            'grace_until' => null,
            'slots' => (object) [
                'base:plan' => [
                    'state' => 'active',
                    'plan_version' => $planVersion,
                ],
            ],
            'features' => (object) [
                'org.holding_mode' => true,
                'ai.mcp.enabled' => true,
                'comms.messenger.enabled' => true,
            ],
            'limits' => (object) [],
        ];

        $policyDigest = JcsDigest::ofCanonical(
            $this->jcs->canonicalize(json_encode($policyFields, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION), zeroFloat: true),
        )->value;

        $payload = $this->jcs->canonicalize(
            json_encode($policyFields + [
                'schema_version' => 1,
                'account_id' => $accountId,
                'policy_epoch' => $policyEpoch,
                'policy_digest' => $policyDigest,
                'issued_at' => $issuedAt,
                'expires_at' => $expiresAt,
                'read_stale_until' => $readStaleUntil,
                'signing_alg' => 'Ed25519',
                'key_id' => $keyId,
            ], JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION),
            zeroFloat: true,
        );

        try {
            $signature = sodium_crypto_sign_detached(self::DOMAIN.$payload, $secret);
        } finally {
            sodium_memzero($secret);
        }

        if (strlen($signature) !== SODIUM_CRYPTO_SIGN_BYTES) {
            throw new RuntimeException('Failed to sign entitlement snapshot.');
        }

        return [
            'payload' => $payload,
            'key_id' => $keyId,
            'signature' => bin2hex($signature),
            'issued_at' => $issuedAt,
            'expires_at' => $expiresAt,
            'stale_until' => $readStaleUntil,
        ];
    }
}
