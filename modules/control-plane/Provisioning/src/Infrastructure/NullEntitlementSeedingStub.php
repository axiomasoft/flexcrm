<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Provisioning\Infrastructure;

use Brick\Math\BigDecimal;
use DateTimeImmutable;
use DateTimeZone;
use FlexChassis\Runtime\FileSecrets;
use FlexChassis\Wire\Jcs\JcsCanonicalizer;
use FlexChassis\Wire\Jcs\JcsDigest;
use FlexCrm\Modules\Provisioning\Contracts\EntitlementSeedingPort;
use FlexCrm\Modules\Provisioning\Contracts\ProvisionAccountCommand;
use Illuminate\Contracts\Config\Repository;
use RuntimeException;

final readonly class NullEntitlementSeedingStub implements EntitlementSeedingPort
{
    public function __construct(private Repository $config) {}

    public function reserve(ProvisionAccountCommand $command, string $accountId): void
    {
        if ($command->entitlements->funding_mode !== 'pre_billing_stub') {
            throw ProvisionAccountCommand::problem('funding_mode_unavailable', 422, 'This funding mode is unavailable in M1.');
        }
    }

    public function release(string $operationId, string $accountId): void
    {
        // M1 pre-billing reservations produce no external allocation.
    }

    public function snapshot(ProvisionAccountCommand $command, string $accountId): array
    {
        $this->reserve($command, $accountId);
        $directory = $this->config->get('provisioning.signing_key_directory');
        if (!is_string($directory) || $directory === '') {
            throw new RuntimeException('Entitlement signing key mount is required.');
        }
        ['kid' => $keyId, 'key' => $seed] = (new FileSecrets($directory))
            ->key('entitlement-snapshot.json', SODIUM_CRYPTO_SIGN_SEEDBYTES, maximumBytes: SODIUM_CRYPTO_SIGN_SEEDBYTES);
        if (strlen($keyId) < 4) {
            throw new RuntimeException('Invalid entitlement signing key identifier.');
        }
        $entitlements = $command->entitlements;
        $slots = array_fill_keys(['base:plan', ...$entitlements->vertical_slots, ...($entitlements->addon_slots ?? [])], [
            'state' => 'active', 'plan_version' => $entitlements->base_plan_version,
        ]);
        $limits = [];
        foreach ($entitlements->quota_overrides as $name => $limit) {
            if ($limit !== null && !is_string($limit)) {
                throw new RuntimeException('Quota limit must be an exact decimal string or null.');
            }
            $limits[$name] = $limit === null ? null : (string) BigDecimal::of($limit);
        }

        $now = new DateTimeImmutable('now', new DateTimeZone('UTC'));
        $issued = $now->format(DATE_ATOM);
        $expires = $now->modify('+5 minutes')->format(DATE_ATOM);
        $stale = $now->modify('+15 minutes')->format(DATE_ATOM);
        $policy = [
            'account_billing_state' => 'active', 'grace_state' => 'none',
            'org_mode' => $command->account->org_mode, 'grace_until' => null, 'slots' => (object) $slots,
            'features' => (object) ['org.holding_mode' => $command->account->org_mode === 'holding'],
            'limits' => (object) $limits,
        ];
        $jcs = new JcsCanonicalizer();
        $payload = $jcs->canonicalize(json_encode($policy + [
            'schema_version' => 1, 'account_id' => $accountId, 'policy_epoch' => 1,
            'policy_digest' => JcsDigest::ofCanonical($jcs->canonicalize(json_encode($policy, JSON_THROW_ON_ERROR), zeroFloat: true))->value,
            'issued_at' => $issued, 'expires_at' => $expires, 'read_stale_until' => $stale,
            'signing_alg' => 'Ed25519', 'key_id' => $keyId,
        ], JSON_THROW_ON_ERROR), zeroFloat: true);
        $secret = sodium_crypto_sign_secretkey(sodium_crypto_sign_seed_keypair($seed));
        try {
            $signature = bin2hex(sodium_crypto_sign_detached($payload, $secret));
        } finally {
            sodium_memzero($secret);
            sodium_memzero($seed);
        }

        return ['payload' => $payload, 'key_id' => $keyId, 'signature' => $signature,
            'issued_at' => $issued, 'expires_at' => $expires, 'stale_until' => $stale];
    }
}
