<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Settings\Infrastructure\Cache;

use Closure;
use FlexChassis\Kernel\Database\ExternalIoGuard;
use FlexCrm\Modules\Settings\Domain\Contracts\EffectiveSettingsCache;
use FlexCrm\Sdk\Settings\SettingsScopeLevel;
use Illuminate\Database\ConnectionInterface;
use InvalidArgumentException;
use JsonException;

/**
 * Lock-free Redis Cluster compatible effective settings cache (`{cfg:<accountId>}` hash tag, `< 1ms` GET).
 * Uses atomic epoch keys `{cfg:<accountId>}:epoch` + `{cfg:<accountId>}:v<epoch>:<hash>` (zero `KEYS *`, zero PG `LISTEN/NOTIFY`).
 * Strictly guarded by `ExternalIoGuard::assertOutsideTransaction()` (`S04`).
 */
final readonly class RedisEffectiveSettingsCache implements EffectiveSettingsCache
{
    private const string SINK_NAME = 'redis.effective_settings_cache';

    /**
     * @param object $redis Redis connection/client supporting `get(string)`, `setex(string, int, string)`, `incr(string)`
     * @param ConnectionInterface|(Closure(): ?ConnectionInterface)|null $dbConnectionGuard
     */
    public function __construct(
        private object $redis,
        private ConnectionInterface|Closure|null $dbConnectionGuard = null,
    ) {}

    public function get(string $accountId, string $cacheKey): ?array
    {
        self::assertNonEmpty($accountId, 'accountId');
        self::assertNonEmpty($cacheKey, 'cacheKey');
        $this->assertOutsideTransaction();

        $epoch = $this->currentEpoch($accountId);
        $entryKey = self::entryKey($accountId, $epoch, $cacheKey);
        $raw = $this->redisGet($entryKey);
        if ($raw === null || $raw === '') {
            return null;
        }

        try {
            $decoded = json_decode($raw, true, 16, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return null;
        }

        if (! is_array($decoded)) {
            return null;
        }

        $settingKey = $decoded['setting_key'] ?? null;
        $valueJson = $decoded['value_json'] ?? null;
        $levelOrd = $decoded['effective_level'] ?? null;
        $scopeRef = $decoded['effective_scope_ref'] ?? null;
        $locked = $decoded['locked'] ?? null;
        $isSecret = $decoded['is_secret'] ?? null;

        if (
            ! is_string($settingKey)
            || ! is_string($valueJson)
            || ! is_int($levelOrd)
            || ! is_string($scopeRef)
            || ! is_bool($locked)
            || ! is_bool($isSecret)
        ) {
            return null;
        }

        $level = SettingsScopeLevel::tryFrom($levelOrd);
        if ($level === null) {
            return null;
        }

        return [
            'setting_key' => $settingKey,
            'value_json' => $valueJson,
            'effective_level' => $level,
            'effective_scope_ref' => $scopeRef,
            'locked' => $locked,
            'is_secret' => $isSecret,
        ];
    }

    public function put(string $accountId, string $cacheKey, array $setting, int $ttlSeconds = 300, ?int $epoch = null): void
    {
        self::assertNonEmpty($accountId, 'accountId');
        self::assertNonEmpty($cacheKey, 'cacheKey');
        $this->assertOutsideTransaction();

        $ttl = max(1, $ttlSeconds);
        $liveEpoch = $this->currentEpoch($accountId);
        if ($epoch !== null) {
            if ($epoch < 1 || $liveEpoch !== $epoch) {
                // Concurrent commit already bumped the account epoch; drop stale cache population.
                return;
            }
            $targetEpoch = $epoch;
        } else {
            $targetEpoch = $liveEpoch;
        }

        $entryKey = self::entryKey($accountId, $targetEpoch, $cacheKey);

        $safeValueJson = $setting['is_secret']
            ? json_encode('[REDACTED]', JSON_THROW_ON_ERROR)
            : $setting['value_json'];

        $payload = json_encode(
            [
                'setting_key' => $setting['setting_key'],
                'value_json' => $safeValueJson,
                'effective_level' => $setting['effective_level']->value,
                'effective_scope_ref' => $setting['effective_scope_ref'],
                'locked' => $setting['locked'],
                'is_secret' => $setting['is_secret'],
            ],
            JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE,
        );

        $this->redisSetEx($entryKey, $ttl, $payload);
    }

    public function invalidateAccount(string $accountId): int
    {
        self::assertNonEmpty($accountId, 'accountId');
        $this->assertOutsideTransaction();

        $epochKey = self::epochKey($accountId);
        $next = $this->redisIncr($epochKey);

        // Uninitialized accounts read under baseline epoch `v1`; ensure the first invalidation advances to `v2`.
        if ($next <= 1) {
            $next = $this->redisIncr($epochKey);
        }

        return $next;
    }

    public function currentEpoch(string $accountId): int
    {
        self::assertNonEmpty($accountId, 'accountId');
        $this->assertOutsideTransaction();

        $raw = $this->redisGet(self::epochKey($accountId));
        if ($raw === null || ! is_numeric($raw)) {
            return 1;
        }

        $parsed = (int) $raw;

        return $parsed >= 1 ? $parsed : 1;
    }

    #[\NoDiscard]
    public static function epochKey(string $accountId): string
    {
        return sprintf('{cfg:%s}:epoch', $accountId);
    }

    #[\NoDiscard]
    public static function entryKey(string $accountId, int $epoch, string $cacheKey): string
    {
        return sprintf('{cfg:%s}:v%d:%s', $accountId, $epoch, $cacheKey);
    }

    private function assertOutsideTransaction(): void
    {
        $conn = $this->dbConnectionGuard instanceof Closure
            ? ($this->dbConnectionGuard)()
            : $this->dbConnectionGuard;

        if ($conn instanceof ConnectionInterface) {
            ExternalIoGuard::assertOutsideTransaction($conn, self::SINK_NAME);
        }
    }

    private function redisGet(string $key): ?string
    {
        if (! method_exists($this->redis, 'get')) {
            throw new InvalidArgumentException('Redis driver passed to RedisEffectiveSettingsCache must implement get().');
        }

        $res = $this->redis->get($key);
        if (is_string($res)) {
            return $res;
        }
        if (is_int($res)) {
            return (string) $res;
        }

        return null;
    }

    private function redisSetEx(string $key, int $ttlSeconds, string $payload): void
    {
        if (method_exists($this->redis, 'setex')) {
            $this->redis->setex($key, $ttlSeconds, $payload);

            return;
        }

        if (method_exists($this->redis, 'put')) {
            $this->redis->put($key, $payload, $ttlSeconds);

            return;
        }

        throw new InvalidArgumentException('Redis driver passed to RedisEffectiveSettingsCache must implement setex() or put().');
    }

    private function redisIncr(string $key): int
    {
        if (method_exists($this->redis, 'incr')) {
            $val = $this->redis->incr($key);

            return is_numeric($val) ? (int) $val : 1;
        }

        if (method_exists($this->redis, 'increment')) {
            $val = $this->redis->increment($key);

            return is_numeric($val) ? (int) $val : 1;
        }

        throw new InvalidArgumentException('Redis driver passed to RedisEffectiveSettingsCache must implement incr() or increment().');
    }

    private static function assertNonEmpty(string $value, string $label): void
    {
        if ($value === '') {
            throw new InvalidArgumentException(sprintf('RedisEffectiveSettingsCache %s must not be empty.', $label));
        }
    }
}
