<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Provisioning\Infrastructure;

use FlexCrm\Sdk\Entitlements\TaskEntitlements;
use DateTimeImmutable;
use DateTimeZone;
use Flex\Runtime\FileSecrets;
use Flex\Kernel\Json\JcsCanonicalizer;
use Flex\Kernel\Json\JcsDigest;
use RuntimeException;

/**
 * Signs v1 entitlement snapshots (`flexcrm:entitlement_snapshot:v1:`) directly from mounted
 * Ed25519 keys for tenant bootstrap and periodic snapshot renewal (`org.org_entitlement_cache`).
 */
final readonly class TenantEntitlementSnapshotSigner
{
    private const string DOMAIN = 'flexcrm:entitlement_snapshot:v1:';

    /** The bootstrap standard plan uses smb_pro limits from the tariff catalog. */
    private static function groupLimit(string $planVersion): string
    {
        return match ($planVersion) {
            'solo' => '10',
            'plan_standard_v1', 'smb_pro' => '50',
            'enterprise' => '500',
            default => '0',
        };
    }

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
                'soc.feed.enabled' => true,
                'tasks.processes.enabled' => true,
                'projects.core.enabled' => true,
            ],
            'limits' => (object) [
                'storage.gb.max' => '100',
                'soc.groups_max' => self::groupLimit($planVersion),
            ],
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

    /**
     * Signs a compact `EntitlementSnapshot v2` (`flexcrm:entitlement_snapshot:v2:`) JSON document
     * for Redis cell caches (`{ent:<accountId>}:snapshot:v2`).
     */
    public function signV2(
        string $accountId,
        int $policyEpoch,
        string $orgMode,
        string $planVersion,
        ?DateTimeImmutable $now = null,
    ): string {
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
        $staleUntil = $utcNow->modify('+900 seconds')->format(DATE_ATOM);

        $policyFields = [
            'account_billing_state' => 'active',
            'billing_state' => 'active',
            'grace_state' => 'none',
            'org_mode' => $orgMode === 'holding' ? 'holding' : 'single',
            'grace_until' => null,
            'base_plan' => [
                'slot_key' => 'plan:base',
                'plan_code' => 'enterprise',
                'purchased_seats' => 100,
                'grace_excess_seats' => 0,
                'grace_ends_at' => null,
                'pool_epoch' => 1,
            ],
            'slots' => (object) [
                'base:plan' => [
                    'state' => 'active',
                    'plan_version' => $planVersion,
                ],
            ],
            'features' => (object) [
                'accounting.aifina_federation.enabled' => true,
                'ai.mcp.enabled' => true,
                'ai.mcp_write.enabled' => true,
                'attendance.core.enabled' => true,
                'boards.core.enabled' => true,
                'boards.scrum.enabled' => true,
                'calendar.core.enabled' => true,
                'calendar.resource_booking' => true,
                'calendar.resource_booking.enabled' => true,
                'commerce.b2b_quotes.enabled' => true,
                'commerce.catalog.enabled' => true,
                'commerce.core.enabled' => true,
                'commerce.enabled' => true,
                'commerce.inventory.enabled' => true,
                'commerce.promotions.enabled' => true,
                'commerce.shipping.enabled' => true,
                'commerce.storefront.enabled' => true,
                'commerce.subscriptions.enabled' => true,
                'comms.messenger.enabled' => true,
                'soc.feed.enabled' => true,
                'crm.account_health.enabled' => true,
                'feed.enabled' => true,
                'files.core.enabled' => true,
                'files.enabled' => true,
                'mcp.write.enabled' => true,
                'org.holding_mode' => true,
                'projects.core.enabled' => true,
                'sales.analytics.enabled' => true,
                'sales.core.enabled' => true,
                'sales.enabled' => true,
                'sales.marketing.enabled' => true,
                'sales.pipelines.enabled' => true,
                'signature.enabled' => true,
                'sites.enabled' => true,
                'smart_process.core.enabled' => true,
                'smart_process.custom_create.enabled' => true,
                'tasks.approvals.enabled' => true,
                'tasks.core.enabled' => true,
                'tasks.dependencies.enabled' => true,
                TaskEntitlements::DYNAMIC_WORKFLOWS => true,
                'tasks.kpi.enabled' => true,
                'tasks.processes.enabled' => true,
                'tasks.projects.enabled' => true,
                'tasks.recurrence.enabled' => true,
                'tasks.recurrence_dependencies_kpi.enabled' => true,
                'vaulter.collab' => true,
                'vaulter.doc_templates_pdf' => true,
                'vaulter.sheets' => true,
                'workflows.automation.enabled' => true,
                'workflows.core.enabled' => true,
                'workflows.dynamic.enabled' => true,
            ],
            'limits' => (object) [
                'storage.gb.max' => '100',
                'soc.groups_max' => self::groupLimit($planVersion),
            ],
        ];

        $policyDigest = JcsDigest::ofCanonical(
            $this->jcs->canonicalize(json_encode($policyFields, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION), zeroFloat: true),
        )->value;

        $unsigned = $policyFields + [
            'schema_version' => 2,
            'account_id' => $accountId,
            'policy_epoch' => $policyEpoch,
            'policy_digest' => $policyDigest,
            'issued_at' => $issuedAt,
            'expires_at' => $expiresAt,
            'stale_until' => $staleUntil,
            'read_stale_until' => $staleUntil,
            'signing_alg' => 'Ed25519',
            'key_id' => $keyId,
        ];

        $canonicalUnsigned = $this->jcs->canonicalize(
            json_encode($unsigned, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION),
            zeroFloat: true,
        );

        try {
            $signature = sodium_crypto_sign_detached('flexcrm:entitlement_snapshot:v2:'.$canonicalUnsigned, $secret);
        } finally {
            sodium_memzero($secret);
        }

        if (strlen($signature) !== SODIUM_CRYPTO_SIGN_BYTES) {
            throw new RuntimeException('Failed to sign v2 entitlement snapshot.');
        }

        return $this->jcs->canonicalize(
            json_encode($unsigned + [
                'signature_ed25519' => sodium_bin2base64($signature, SODIUM_BASE64_VARIANT_URLSAFE_NO_PADDING),
            ], JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION),
            zeroFloat: true,
        );
    }

    /**
     * Signs a v1 entitlement snapshot (`entitlement_snapshot:v1:`) JSON document for
     * `RedisSignedEntitlementGate` (`central_ent:snap:v1:<accountId>` in Redis DB 1).
     */
    public function signV1Redis(
        string $accountId,
        int $policyEpoch,
        string $orgMode,
        string $planVersion,
        ?DateTimeImmutable $now = null,
    ): string {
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

        $unsigned = [
            'schema_version' => 1,
            'account_id' => $accountId,
            'policy_epoch' => $policyEpoch,
            'org_mode' => $orgMode === 'holding' ? 'holding' : 'single',
            'plan_version' => $planVersion,
            'issued_at' => $issuedAt,
            'expires_at' => $expiresAt,
            'signing_alg' => 'Ed25519',
            'key_id' => $keyId,
            'features' => (object) [
                'comms.messenger.enabled' => true,
                'soc.feed.enabled' => true,
                'comms.voice_messages.enabled' => true,
                'comms.webhooks.enabled' => true,
                'feed.enabled' => true,
                'files.core.enabled' => true,
                'files.enabled' => true,
                'vaulter.collab' => true,
                'vaulter.doc_templates_pdf' => true,
                'vaulter.sheets' => true,
                'ai.mcp.enabled' => true,
                'org.holding_mode' => true,
            ],
            'limits' => (object) [
                'storage.gb.max' => '100',
                'soc.groups_max' => self::groupLimit($planVersion),
            ],
        ];

        $canonicalUnsigned = $this->jcs->canonicalize(
            json_encode($unsigned, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION),
            zeroFloat: true,
        );

        try {
            $signature = sodium_crypto_sign_detached('flexcrm:entitlement_snapshot:v1:'.$canonicalUnsigned, $secret);
        } finally {
            sodium_memzero($secret);
        }

        if (strlen($signature) !== SODIUM_CRYPTO_SIGN_BYTES) {
            throw new RuntimeException('Failed to sign v1 Redis entitlement snapshot.');
        }

        return $this->jcs->canonicalize(
            json_encode($unsigned + [
                'signature_ed25519' => base64_encode($signature),
            ], JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION),
            zeroFloat: true,
        );
    }
}
