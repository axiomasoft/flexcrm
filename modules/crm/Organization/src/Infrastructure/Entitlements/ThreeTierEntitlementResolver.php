<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Organization\Infrastructure\Entitlements;

use Closure;
use DateTimeImmutable;
use FlexChassis\Kernel\Database\TenantBindingMismatchException;
use FlexChassis\Kernel\Entitlements\EntitlementDecision;
use FlexChassis\Kernel\Entitlements\TariffGatePort;
use FlexChassis\Wire\Client\WireClient;
use FlexChassis\Wire\Client\WireDeadlineBudget;
use FlexChassis\Wire\Signing\WireContext;
use FlexChassis\Wire\WireError;
use FlexChassis\Wire\WireOperation;
use FlexChassis\Wire\WireOutcome;
use FlexCrm\Modules\Organization\Contracts\VerticalSlotReader;
use Illuminate\Database\QueryException;
use Illuminate\Redis\Connections\Connection;
use Illuminate\Support\Str;
use InvalidArgumentException;
use RuntimeException;
use stdClass;

final class ThreeTierEntitlementResolver implements TariffGatePort, VerticalSlotReader
{
    /** @var array<string, array{?stdClass, bool, bool}>|null */
    private ?array $memo = null;

    /** @param Closure(string): WireContext $wireContext */
    public function __construct(
        private readonly Connection|Closure $redis,
        private readonly WireClient $wire,
        private readonly Closure $wireContext,
        private readonly TenantEntitlementCacheRepository $local,
        private readonly Ed25519SnapshotVerifier $verifier,
        private readonly ?Closure $clock = null,
    ) {}

    public function withinRequest(Closure $work): mixed
    {
        $frame = clone $this;
        $frame->memo = [];
        try {
            return $work($frame);
        } finally {
            $frame->memo = null;
        }
    }

    public function hasFeature(string $accountId, string $featureKey, bool $write = false, int $minimumEpoch = 1): bool
    {
        [$snapshot, $blocked] = $this->resolve($accountId, $featureKey, $write, $minimumEpoch);

        return !$blocked && ($snapshot?->features->{$featureKey} ?? false) === true;
    }

    public function requireFeature(
        string $accountId, string $featureKey, bool $write = false, int $minimumEpoch = 1,
    ): EntitlementDecision {
        [$snapshot, $blocked, $stale] = $this->resolve($accountId, $featureKey, $write, $minimumEpoch);
        if ($blocked || ($snapshot?->features->{$featureKey} ?? false) !== true) {
            throw new WireError('tariff_feature_disabled', 403, 'The selected plan or slot does not license this feature.');
        }

        return new EntitlementDecision($snapshot->policy_epoch, $stale);
    }

    public function verticalSlotState(string $account, string $slot, bool $write, int $minimumEpoch): ?string
    {
        if (preg_match('/\Aapp:([a-z][a-z0-9_]{1,30})\z/', $slot, $match) !== 1) {
            throw new InvalidArgumentException('Invalid vertical slot.');
        }
        [$snapshot, $blocked] = $this->resolve($account, 'vert.'.$match[1].'.enabled', $write, $minimumEpoch);
        $entry = $snapshot?->slots->{$slot} ?? null;
        $now = $this->now();
        if ($blocked || $entry === null
            || (isset($entry->effective_from) && (new DateTimeImmutable($entry->effective_from))->getTimestamp() > $now)
            || (isset($entry->effective_until) && (new DateTimeImmutable($entry->effective_until))->getTimestamp() <= $now)) {
            return null;
        }

        return $entry->state;
    }

    public function limitFor(
        string $accountId, string $quotaKey, bool $write = false, int $minimumEpoch = 1, bool $localEntityCap = false,
    ): ?string {
        [$snapshot, $blocked] = $this->resolve($accountId, $quotaKey, $write || !$localEntityCap, $minimumEpoch);
        if ($blocked || !property_exists($snapshot->limits, $quotaKey)) {
            return '0';
        }

        return $snapshot->limits->{$quotaKey};
    }

    /** @return array{?stdClass, bool, bool} */
    private function resolve(string $account, string $key, bool $write, int $minimum): array
    {
        $this->wire->refuseInsideTransaction();
        if (preg_match(WireContext::UUID_V7, $account) !== 1 || $minimum < 1 || strlen($key) > 120
            || preg_match('/\A[a-z][a-z0-9_]*(?:\.[a-z][a-z0-9_]*)+\z/', $key) !== 1) {
            throw new InvalidArgumentException('Invalid entitlement lookup.');
        }
        $memoKey = $account.':'.$key.':'.(int) $write.':'.$minimum;
        $resolved = $this->memo[$memoKey] ?? $this->load($account, $key, $minimum);
        [$snapshot, $blocked, $fallback] = $resolved;
        if (!$blocked) {
            $now = $this->now();
            $issued = (new DateTimeImmutable($snapshot->issued_at))->getTimestamp();
            if ($issued > $now) {
                throw $this->verifier->unverifiable($account, 'snapshot_issued_in_future');
            }
            if ($now > $issued + ($fallback && !$write ? 900 : 300)) {
                throw self::stale();
            }
        }
        if ($this->memo !== null) {
            $this->memo[$memoKey] = $resolved;
        }

        return [$snapshot, $blocked, $fallback];
    }

    /** @return array{?stdClass, bool, bool} */
    private function load(string $account, string $key, int $minimum): array
    {
        $cache = $this->localRow($account);
        [$envelope, $kill, $epoch] = $this->redisSnapshot($account, $key);
        if (!in_array($kill, [null, false, '1'], true)) {
            throw $this->verifier->unverifiable($account, 'redis_kill_value');
        }
        if ($epoch !== false && $epoch !== null && (!is_string($epoch)
            || preg_match('/\A[1-9][0-9]{0,15}\z/', $epoch) !== 1 || (int) $epoch > 9_007_199_254_740_991)) {
            throw $this->verifier->unverifiable($account, 'redis_epoch');
        }
        $minimum = max($minimum, (int) $epoch, (int) ($cache->policy_epoch ?? 0));

        if ($envelope !== false && $envelope !== null) {
            if (!is_string($envelope)) {
                throw $this->verifier->unverifiable($account, 'redis_value');
            }
            $snapshot = $this->verifier->verifyEnvelope($account, $envelope);
            $saved = $this->checkEpoch($account, $snapshot, $minimum, $cache);
            if ($this->now() <= (new DateTimeImmutable($snapshot->expires_at))->getTimestamp()) {
                if ($saved === null || new DateTimeImmutable($snapshot->issued_at) > new DateTimeImmutable($saved->issued_at)) {
                    $this->persist($account, $snapshot, json_decode($envelope, false, flags: JSON_THROW_ON_ERROR), $minimum);
                }

                return [$snapshot, $kill === '1', false];
            }
        }
        if ($kill === '1') {
            return [null, true, false];
        }
        try {
            $acquired = $this->redis()->set('ent:refresh:'.$account, '1', 'EX', 3, 'NX');
        } catch (RuntimeException|\RedisException|\Predis\Connection\ConnectionException) {
            $acquired = true;
        }
        if (!$acquired) {
            throw self::stale();
        }
        $snapshot = $this->pull($account, $minimum, $cache);
        if ($snapshot !== null) {
            return [$snapshot, false, false];
        }
        if ($cache === null) {
            throw self::stale();
        }
        if (!is_string($cache->payload_jcs ?? null) || !is_string($cache->ed25519_sig ?? null) || !is_string($cache->key_id ?? null)) {
            throw $this->verifier->unverifiable($account, 'local_snapshot_encoding');
        }
        $snapshot = $this->verifier->verify($account, $cache->payload_jcs, $cache->ed25519_sig, $cache->key_id);
        $this->checkEpoch($account, $snapshot, $minimum, $cache);
        if ($snapshot->policy_epoch !== (int) $cache->policy_epoch) {
            throw $this->verifier->unverifiable($account, 'local_epoch_mismatch');
        }

        return [$snapshot, false, true];
    }

    private function pull(string $account, int $minimum, ?stdClass $cache): ?stdClass
    {
        $context = ($this->wireContext)($account);
        if ($context->accountId !== $account || $context->audienceCell !== 'central') {
            throw $this->verifier->unverifiable($account, 'wire_account_mismatch');
        }
        try {
            $result = $this->wire->call(
                new WireOperation('cp.entitlements.get_signed_snapshot', 'GET', '/internal/v1/entitlements/'.$account.'/snapshot', false, true),
                $context,
                (string) Str::uuid7(),
                null,
                json_encode(['min_epoch' => $minimum], JSON_THROW_ON_ERROR),
                budget: WireDeadlineBudget::start(350),
            )->result;
        } catch (WireError $error) {
            if ($error->status === 504) {
                return null;
            }
            throw $this->verifier->unverifiable($account, 'wire_receipt');
        }
        if ($result->outcome === WireOutcome::Unknown) {
            return null;
        }
        if ($result->outcome !== WireOutcome::Applied || !$result->data instanceof stdClass) {
            if ($result->status >= 500) {
                throw self::stale();
            }
            throw $this->verifier->unverifiable($account, 'snapshot_rejected');
        }
        $snapshot = $this->verifier->verifyEnvelope($account, $this->verifier->encode($result->data));
        $this->checkEpoch($account, $snapshot, $minimum, $cache);
        $issued = (new DateTimeImmutable($snapshot->issued_at))->getTimestamp();
        $now = $this->now();
        if ($issued > $now) {
            throw $this->verifier->unverifiable($account, 'snapshot_issued_in_future');
        }
        if ($now > $issued + 300) {
            throw self::stale();
        }
        $this->persist($account, $snapshot, $result->data, $minimum);

        return $snapshot;
    }

    private function persist(string $account, stdClass $snapshot, stdClass $envelope, int $minimum): void
    {
        $encoded = $envelope->signature_ed25519;
        $signature = bin2hex(base64_decode(strtr($encoded, '-_', '+/'), true));
        try {
            if (!$this->local->store($account, $snapshot, $this->verifier->encode($snapshot), $signature)) {
                $latest = $this->localRow($account);
                if ($latest === null) {
                    throw self::stale();
                }
                $this->checkEpoch($account, $snapshot, $minimum, $latest);
            }
        } catch (TenantBindingMismatchException) {
            throw $this->verifier->unverifiable($account, 'tenant_binding');
        } catch (QueryException) {
            throw self::stale();
        }
    }

    private function checkEpoch(string $account, stdClass $snapshot, int $minimum, ?stdClass $cache): ?stdClass
    {
        $epoch = (int) ($cache->policy_epoch ?? 0);
        if ($snapshot->policy_epoch < max($minimum, $epoch)) {
            throw $this->verifier->unverifiable($account, 'epoch_rollback');
        }
        if ($cache !== null && $snapshot->policy_epoch === $epoch) {
            $saved = $this->verifier->verify($account, $cache->payload_jcs ?? '', $cache->ed25519_sig ?? '', $cache->key_id ?? '');
            if ($saved->policy_epoch !== $epoch || $snapshot->policy_digest !== $saved->policy_digest) {
                throw $this->verifier->unverifiable($account, 'epoch_policy_mismatch');
            }

            return $saved;
        }

        return null;
    }

    /** @return array{mixed, mixed, mixed} */
    private function redisSnapshot(string $account, string $key): array
    {
        try {
            $values = $this->redis()->mget(['ent:snap:v1:'.$account, 'ent:kill:v1:'.$account.':'.$key, 'ent:epoch:v1:'.$account]);
        } catch (RuntimeException|\RedisException|\Predis\Connection\ConnectionException) {
            return [null, null, null];
        }
        if ($values === false) {
            return [null, null, null];
        }
        if (!is_array($values) || !array_is_list($values) || count($values) !== 3) {
            throw $this->verifier->unverifiable($account, 'redis_result_shape');
        }

        return $values;
    }

    private function redis(): Connection
    {
        return $this->redis instanceof Closure ? ($this->redis)() : $this->redis;
    }

    private function localRow(string $account): ?stdClass
    {
        try {
            $row = $this->local->find($account);
            if ($row !== null && ($row->account_id !== $account || (int) $row->policy_epoch < 1)) {
                throw new TenantBindingMismatchException('Entitlement cache row does not match its tenant.');
            }

            return $row;
        } catch (TenantBindingMismatchException) {
            throw $this->verifier->unverifiable($account, 'tenant_binding');
        } catch (QueryException) {
            throw self::stale();
        }
    }

    private function now(): int
    {
        return $this->clock === null ? time() : ($this->clock)();
    }

    private static function stale(): WireError
    {
        return new WireError('entitlement_snapshot_stale', 503, 'A fresh entitlement snapshot is unavailable.', true);
    }
}
