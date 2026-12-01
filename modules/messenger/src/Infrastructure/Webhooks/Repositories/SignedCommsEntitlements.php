<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Audit\Infrastructure\Webhooks\Repositories;

use DateTimeImmutable;
use FlexChassis\Kernel\Ports\TariffGatePort;
use FlexChassis\Runtime\{ConnectionHygiene, FileSecrets};
use FlexChassis\Wire\Jcs\JcsCanonicalizer;
use Illuminate\Contracts\Redis\Factory;
use Ramsey\Uuid\Uuid;
use RuntimeException;
use stdClass;

final class SignedCommsEntitlements implements TariffGatePort
{
    private const array KEYS = [
        'comms.messenger.enabled', 'comms.voice_messages.enabled', 'comms.webhooks.enabled',
        'soc.feed.enabled', 'soc.announcements.requires_ack', 'soc.groups_max', 'soc.post_attachments_max',
        'soc.poll_options_max', 'soc.fanout_batch_size', 'audit.retention_days',
    ];

    /** Request-scoped and held only for the current admitted account. */
    private ?stdClass $snapshot = null;
    private array $disabled = [];
    private int $expires = 0;

    public function __construct(private readonly Factory $redis, private readonly FileSecrets $secrets,
        private readonly ConnectionHygiene $hygiene, private readonly JcsCanonicalizer $jcs) {}

    public function hasFeature(string $accountId, string $featureKey): bool
    {
        $snapshot = $this->load($accountId, $featureKey);

        return !isset($this->disabled[$featureKey]) && ($snapshot->features->{$featureKey} ?? null) === true;
    }

    public function requireFeature(string $accountId, string $featureKey): void
    {
        if (!$this->hasFeature($accountId, $featureKey)) {
            throw new RuntimeException('Tariff feature is disabled.');
        }
    }

    public function limitFor(string $accountId, string $quotaKey): ?string
    {
        $snapshot = $this->load($accountId, $quotaKey);
        if (isset($this->disabled[$quotaKey])) {
            return '0';
        }
        if (!property_exists($snapshot->limits, $quotaKey)) {
            throw new RuntimeException('The entitlement snapshot omits a required quota.');
        }
        $value = $snapshot->limits->{$quotaKey};
        if ($value !== null && (!is_string($value) || preg_match('/\A(?:0|[1-9][0-9]{0,63})\z/', $value) !== 1)) {
            throw new RuntimeException('The entitlement snapshot contains an invalid quota.');
        }

        return $value;
    }

    private function load(string $account, string $key): stdClass
    {
        if (!Uuid::isValid($account) || !in_array($key, self::KEYS, true)) {
            throw new RuntimeException('Invalid Comms entitlement lookup.');
        }
        if ($key !== 'comms.webhooks.enabled' && $this->snapshot?->account_id === $account && $this->expires > time()) {
            return $this->snapshot;
        }

        $this->hygiene->assertIdle();
        $values = $this->redis->connection('central')->mget([
            'ent:snap:v1:'.$account, 'ent:epoch:v1:'.$account,
            ...array_map(static fn (string $metric): string => 'ent:kill:v1:'.$account.':'.$metric, self::KEYS),
        ]);
        if (!is_array($values) || !array_is_list($values) || count($values) !== 2 + count(self::KEYS)) {
            throw new RuntimeException('Comms entitlement authority is unavailable.');
        }
        [$json, $epoch] = $values;
        if (!is_string($json) || strlen($json) > 1_048_576 || !is_string($epoch) || preg_match('/\A[1-9][0-9]{0,15}\z/', $epoch) !== 1
            || $this->jcs->canonicalize($json, zeroFloat: true) !== $json) {
            throw new RuntimeException('Comms entitlement snapshot is unverifiable.');
        }
        $snapshot = json_decode($json, flags: JSON_THROW_ON_ERROR);
        if (!$snapshot instanceof stdClass || ($snapshot->schema_version ?? null) !== 1
            || ($snapshot->signing_alg ?? null) !== 'Ed25519'
            || ($snapshot->account_id ?? null) !== $account || ($snapshot->policy_epoch ?? null) !== (int) $epoch
            || !($snapshot->features ?? null) instanceof stdClass || !($snapshot->limits ?? null) instanceof stdClass) {
            throw new RuntimeException('Comms entitlement snapshot is unverifiable.');
        }
        $this->verify($snapshot);
        $expires = $this->expiresAt($snapshot);
        $disabled = [];
        foreach (array_slice($values, 2) as $index => $kill) {
            if ($kill === '1') {
                $disabled[self::KEYS[$index]] = true;
            } elseif ($kill !== null && $kill !== false) {
                throw new RuntimeException('Comms entitlement revocation state is unverifiable.');
            }
        }
        $this->snapshot = $snapshot;
        $this->expires = $expires;
        $this->disabled = $disabled;

        return $snapshot;
    }

    private function verify(stdClass $snapshot): void
    {
        if (!is_string($snapshot->key_id ?? null) || !is_string($snapshot->signature_ed25519 ?? null)) {
            throw new RuntimeException('Comms entitlement signature is missing.');
        }
        $ring = json_decode($this->secrets->read('keys.json'), flags: JSON_THROW_ON_ERROR);
        $key = $ring->keys->{$snapshot->key_id} ?? null;
        $public = is_string($key->public_key ?? null) ? base64_decode($key->public_key, true) : false;
        $signature = base64_decode($snapshot->signature_ed25519, true);
        $unsigned = clone $snapshot;
        unset($unsigned->signature_ed25519);
        $payload = $this->jcs->canonicalize(json_encode($unsigned, JSON_THROW_ON_ERROR), zeroFloat: true);

        if (!in_array($key->status ?? null, ['active', 'verify_only'], true)
            || $public === false || strlen($public) !== SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES
            || $signature === false || strlen($signature) !== SODIUM_CRYPTO_SIGN_BYTES
            || !sodium_crypto_sign_verify_detached($signature, 'flexcrm:entitlement_snapshot:v1:'.$payload, $public)) {
            throw new RuntimeException('Comms entitlement signature is unverifiable.');
        }
    }

    private function expiresAt(stdClass $snapshot): int
    {
        $issued = is_string($snapshot->issued_at ?? null) ? DateTimeImmutable::createFromFormat(DATE_ATOM, $snapshot->issued_at) : false;
        $expires = is_string($snapshot->expires_at ?? null) ? DateTimeImmutable::createFromFormat(DATE_ATOM, $snapshot->expires_at) : false;
        if ($issued === false || $expires === false || $issued->getTimestamp() > time() || $expires->getTimestamp() <= time()
            || $expires->getTimestamp() !== $issued->getTimestamp() + 300) {
            throw new RuntimeException('Comms entitlement snapshot is stale.');
        }

        return $expires->getTimestamp();
    }
}
