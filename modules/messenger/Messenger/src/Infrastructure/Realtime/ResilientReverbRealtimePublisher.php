<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Messenger\Infrastructure\Realtime;

use Closure;
use FlexChassis\Runtime\ConnectionHygiene;
use FlexCrm\Modules\Notifications\Contracts\RealtimeChannelNames;
use FlexCrm\Modules\Notifications\Contracts\RealtimeBroker;
use FlexCrm\Modules\Notifications\Domain\RealtimeRejected;
use FlexCrm\Modules\Notifications\Domain\RealtimeUserKey;
use FlexCrm\Modules\Notifications\Infrastructure\Realtime\ReverbCredentials;
use Illuminate\Contracts\Redis\Factory as RedisFactory;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Factory as HttpFactory;
use Illuminate\Redis\Connections\Connection as RedisConnection;
use InvalidArgumentException;
use Ramsey\Uuid\Uuid;
use RuntimeException;

/**
 * Shared Redis-backed 3-phase Lua circuit breaker for Reverb publishing.
 * Never keeps circuit state in worker process memory.
 */
final readonly class ResilientReverbRealtimePublisher implements RealtimeBroker
{
    public const string CB_KEY = 'msg:sys:cb:reverb_primary';
    public const int FAILURE_THRESHOLD = 5;
    public const int OPEN_WINDOW_MS = 15_000;
    public const int PROBE_LEASE_MS = 3_000;

    public const string CHECK_LUA = <<<'LUA'
        if ARGV[4] ~= nil and ARGV[4] ~= '' then
            if string.sub(KEYS[1], 1, string.len(ARGV[4])) ~= ARGV[4] and KEYS[1] ~= 'msg:sys:cb:reverb_primary' then
                return redis.error_reply('ERR CROSS_ACCOUNT_KEY_VIOLATION')
            end
        end
        local vals = redis.call('HMGET', KEYS[1], 'state', 'open_until_ms', 'probe_token', 'probe_until_ms')
        local state = vals[1]
        local openUntil = tonumber(vals[2] or '0')
        local probeToken = vals[3]
        local probeUntil = tonumber(vals[4] or '0')
        local nowMs = tonumber(ARGV[1])
        local probeLeaseMs = tonumber(ARGV[2])
        local newToken = ARGV[3]

        if state == 'open' then
            if openUntil > nowMs then
                return {'reject', vals[2] or '0'}
            end
            redis.call('HSET', KEYS[1], 'state', 'half_open', 'probe_token', newToken, 'probe_until_ms', tostring(nowMs + probeLeaseMs))
            redis.call('PEXPIRE', KEYS[1], 300000)
            return {'allow_probe', newToken}
        end

        if state == 'half_open' then
            if probeToken ~= nil and probeToken ~= '' and probeUntil > nowMs then
                return {'reject', vals[4] or '0'}
            end
            redis.call('HSET', KEYS[1], 'state', 'half_open', 'probe_token', newToken, 'probe_until_ms', tostring(nowMs + probeLeaseMs))
            redis.call('PEXPIRE', KEYS[1], 300000)
            return {'allow_probe', newToken}
        end

        return {'allow', ''}
        LUA;

    public const string FAILURE_LUA = <<<'LUA'
        local nowMs = tonumber(ARGV[1])
        local threshold = tonumber(ARGV[2])
        local openWindowMs = tonumber(ARGV[3])
        local leaseToken = ARGV[4] or ''
        local vals = redis.call('HMGET', KEYS[1], 'state', 'probe_token')
        local state = vals[1]
        local currentToken = vals[2] or ''

        if state == 'half_open' then
            if leaseToken ~= '' and currentToken == leaseToken then
                redis.call('HSET', KEYS[1], 'state', 'open', 'open_until_ms', tostring(nowMs + openWindowMs), 'failures', tostring(threshold))
                redis.call('HDEL', KEYS[1], 'probe_token', 'probe_until_ms')
                redis.call('PEXPIRE', KEYS[1], 300000)
                return 'open'
            end
            return 'open'
        end

        local failures = redis.call('HINCRBY', KEYS[1], 'failures', 1)
        if failures >= threshold then
            redis.call('HSET', KEYS[1], 'state', 'open', 'open_until_ms', tostring(nowMs + openWindowMs))
            redis.call('HDEL', KEYS[1], 'probe_token', 'probe_until_ms')
            redis.call('PEXPIRE', KEYS[1], 300000)
            return 'open'
        end

        redis.call('HSET', KEYS[1], 'state', 'closed')
        redis.call('PEXPIRE', KEYS[1], 300000)
        return 'closed'
        LUA;

    public const string SUCCESS_LUA = <<<'LUA'
        local leaseToken = ARGV[1] or ''
        local vals = redis.call('HMGET', KEYS[1], 'state', 'probe_token')
        local state = vals[1]
        local currentToken = vals[2] or ''

        if state == 'half_open' and leaseToken ~= '' and currentToken ~= leaseToken then
            return 'ignored'
        end

        redis.call('DEL', KEYS[1])
        return 'closed'
        LUA;

    public const string SCOPED_KEY_GUARD_LUA = <<<'LUA'
        local expectedPrefix = 'msg:' .. ARGV[1] .. ':'
        if string.sub(KEYS[1], 1, string.len(expectedPrefix)) ~= expectedPrefix then
            return redis.error_reply('ERR CROSS_ACCOUNT_KEY_VIOLATION')
        end
        return 1
        LUA;

    /** @var Closure(): int */
    private Closure $clockMs;

    public function __construct(
        private HttpFactory $http,
        private ReverbCredentials $credentials,
        private RealtimeChannelNames $names,
        private ConnectionHygiene $hygiene,
        private RedisFactory|RedisConnection $redis,
        ?Closure $clockMs = null,
    ) {
        $this->clockMs = $clockMs ?? static fn (): int => (int) (hrtime(true) / 1_000_000);
    }

    public function publish(array $channels, string $event, array $metadata): void
    {
        foreach ($channels as $channel) {
            if ($this->names->parse($channel) === null) {
                throw new InvalidArgumentException('Invalid Reverb destination.');
            }
        }
        foreach (array_chunk($channels, 100) as $chunk) {
            $this->post('/events', [
                'name' => $event,
                'channels' => $chunk,
                'data' => json_encode((object) $metadata, JSON_THROW_ON_ERROR),
            ]);
        }
    }

    public function terminate(string $userKey): void
    {
        if (RealtimeUserKey::parse($userKey) === null) {
            throw new InvalidArgumentException('Invalid Reverb user key.');
        }

        $this->post('/users/'.$userKey.'/terminate_connections', []);
    }

    public function probe(): void
    {
        $this->request('GET', '/channels', []);
    }

    public function assertAccountScopedKey(string $accountId, string $redisKey): void
    {
        $this->hygiene->assertIdle();
        $result = $this->redisConnection()->eval(self::SCOPED_KEY_GUARD_LUA, 1, $redisKey, $accountId);
        if ($result !== 1) {
            throw new RuntimeException('Cross-account Redis key violation.');
        }
    }

    private function post(string $resource, array $payload): void
    {
        $this->request('POST', $resource, $payload);
    }

    private function request(string $method, string $resource, array $payload): void
    {
        $this->hygiene->assertIdle();
        $conn = $this->redisConnection();
        $nowMs = ($this->clockMs)();
        $candidateToken = Uuid::uuid7()->toString();

        $check = $conn->eval(
            self::CHECK_LUA,
            1,
            self::CB_KEY,
            (string) $nowMs,
            (string) self::PROBE_LEASE_MS,
            $candidateToken,
            '',
        );
        if (!is_array($check) || ($check[0] ?? 'reject') === 'reject') {
            throw new RuntimeException('Reverb circuit is open.');
        }
        $leaseToken = is_string($check[1] ?? null) ? $check[1] : '';

        [$key, $secret, $app, $options] = $this->credentials->read();
        $path = '/apps/'.$app.$resource;
        $body = json_encode((object) $payload, JSON_THROW_ON_ERROR);
        $query = ['auth_key' => $key, 'auth_timestamp' => time(), 'auth_version' => '1.0'];
        if ($method === 'POST') {
            $query['body_md5'] = md5($body);
        }
        ksort($query);
        $canonicalQuery = implode('&', array_map(
            static fn (string $param, string|int $value): string => "{$param}={$value}",
            array_keys($query),
            $query,
        ));
        $query['auth_signature'] = hash_hmac('sha256', "{$method}\n{$path}\n{$canonicalQuery}", $secret);
        $url = sprintf(
            '%s://%s:%d%s?%s',
            $options['scheme'],
            $options['host'],
            $options['port'],
            $path,
            http_build_query($query, '', '&', PHP_QUERY_RFC3986),
        );

        try {
            $request = $this->http->connectTimeout(0.5)->timeout(2)->withoutRedirecting();
            $response = $method === 'GET'
                ? $request->get($url)
                : $request->withBody($body, 'application/json')->post($url);
        } catch (ConnectionException) {
            $this->recordFailure($conn, ($this->clockMs)(), $leaseToken);
            throw new RuntimeException('Reverb did not acknowledge the request.');
        }

        if ($response->serverError() || $response->status() === 429) {
            $this->recordFailure($conn, ($this->clockMs)(), $leaseToken);
            throw new RuntimeException('Reverb is temporarily unavailable.');
        }

        $conn->eval(self::SUCCESS_LUA, 1, self::CB_KEY, $leaseToken);
        if (!$response->successful()) {
            throw new RealtimeRejected('Reverb rejected the request.');
        }
    }

    private function recordFailure(RedisConnection $conn, int $nowMs, string $leaseToken): void
    {
        $conn->eval(
            self::FAILURE_LUA,
            1,
            self::CB_KEY,
            (string) $nowMs,
            (string) self::FAILURE_THRESHOLD,
            (string) self::OPEN_WINDOW_MS,
            $leaseToken,
        );
    }

    private function redisConnection(): RedisConnection
    {
        return $this->redis instanceof RedisFactory
            ? $this->redis->connection('reverb_state')
            : $this->redis;
    }
}
