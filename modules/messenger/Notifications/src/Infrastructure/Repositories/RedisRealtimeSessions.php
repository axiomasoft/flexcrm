<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Notifications\Infrastructure\Repositories;

use FlexChassis\Runtime\ConnectionHygiene;
use FlexCrm\Modules\Notifications\Application\Ports\RealtimeSessions;
use FlexCrm\Modules\Notifications\Domain\RealtimeUserKey;
use Illuminate\Contracts\Redis\Factory;
use Illuminate\Redis\Connections\PhpRedisConnection;
use LogicException;
use RuntimeException;

final readonly class RedisRealtimeSessions implements RealtimeSessions
{
    public const int LIFETIME_SECONDS = 3600;
    public const string SCOPED_KEY_GUARD_LUA = <<<'LUA'
        local prefix = 'msg:' .. ARGV[1] .. ':'
        if string.sub(KEYS[1], 1, string.len(prefix)) ~= prefix then
            return redis.error_reply('ERR CROSS_ACCOUNT_KEY_VIOLATION')
        end
        return 1
        LUA;

    public function __construct(private Factory $redis, private ConnectionHygiene $hygiene) {}

    public function assertAccountPrefix(string $accountId, string $redisKey): void
    {
        if ($this->connection('reverb_state')->eval(self::SCOPED_KEY_GUARD_LUA, 1, $redisKey, $accountId) !== 1) {
            throw new RuntimeException('ERR CROSS_ACCOUNT_KEY_VIOLATION');
        }
    }

    public function epoch(string $userKey): int
    {
        [$account, $actor] = self::identity($userKey);
        $value = $this->connection('reverb_state')->get(self::epochKey($account, $actor));

        return $value === null || $value === false ? 0 : (int) $value;
    }

    public function bind(string $socket, string $userKey, int $epoch): bool
    {
        [$account, $actor] = self::identity($userKey);

        return $this->connection('reverb_state')->eval(<<<'LUA'
            if (redis.call('GET', KEYS[1]) or '0') ~= ARGV[1] then return 0 end
            if redis.call('SET', KEYS[2], ARGV[2], 'EX', ARGV[4], 'NX') == false then return 0 end
            local now = tonumber(redis.call('TIME')[1])
            redis.call('ZREMRANGEBYSCORE', KEYS[3], '-inf', now)
            redis.call('ZADD', KEYS[3], now + tonumber(ARGV[4]), ARGV[3])
            redis.call('EXPIRE', KEYS[3], ARGV[4])
            return 1
            LUA, 3, self::epochKey($account, $actor), self::socketKey($socket), self::actorKeys($account, $actor),
            (string) $epoch, $userKey.':'.$epoch, $userKey, (string) self::LIFETIME_SECONDS) === 1;
    }

    public function matches(string $socket, string $userKey, int $epoch): bool
    {
        [$account, $actor] = self::identity($userKey);

        return $this->connection('reverb_state')->eval(<<<'LUA'
            if (redis.call('GET', KEYS[1]) or '0') ~= ARGV[1] then return 0 end
            if redis.call('GET', KEYS[2]) ~= ARGV[2] then return 0 end
            return 1
            LUA, 2, self::epochKey($account, $actor), self::socketKey($socket), (string) $epoch, $userKey.':'.$epoch) === 1;
    }

    public function forget(string $socket): void
    {
        $this->connection('reverb_state')->del(self::socketKey($socket));
    }

    public function revoke(string $account, string $actor, string $event): array
    {
        $account = str_replace('-', '', $account);
        $keys = $this->connection('reverb_state')->eval(<<<'LUA'
            if redis.call('SET', KEYS[3], '1', 'EX', 86400, 'NX') then
                redis.call('INCR', KEYS[1])
            end
            local now = tonumber(redis.call('TIME')[1])
            redis.call('ZREMRANGEBYSCORE', KEYS[2], '-inf', now)
            return redis.call('ZRANGE', KEYS[2], 0, -1)
            LUA, 3, self::epochKey($account, $actor), self::actorKeys($account, $actor), "reverb:cleared:{$account}:{$event}:{$actor}");
        if (!is_array($keys)) {
            throw new RuntimeException('Unable to revoke Reverb sessions.');
        }

        // Messenger uses the tenant cache connection for its user-epoch and unread projections.
        $cache = $this->connection('cache');
        $applied = $cache->eval(<<<'LUA'
            if redis.call('SET', KEYS[2], '1', 'EX', 86400, 'NX') then
                redis.call('INCR', KEYS[1])
            end
            return 1
            LUA, 2, 'acl:u_ep:'.$actor, "msg:{$account}:revoked:{$event}:{$actor}");
        if ($applied !== 1) {
            throw new RuntimeException('Unable to advance the Messenger epoch.');
        }

        $cursor = '0';
        do {
            // Redis returns physical keys from SCAN. Deleting in Lua avoids applying the client prefix twice.
            $cursor = $cache->eval(<<<'LUA'
                local page = redis.call('SCAN', ARGV[1], 'MATCH', KEYS[1], 'COUNT', 200)
                for _, key in ipairs(page[2]) do
                    redis.call('DEL', key)
                end
                return page[1]
                LUA, 1, "unread:badge:{$actor}:*", $cursor);
            if (!is_string($cursor)) {
                throw new RuntimeException('Unable to scan unread badge keys.');
            }
        } while ($cursor !== '0');

        return $keys;
    }

    private function connection(string $name): PhpRedisConnection
    {
        $this->hygiene->assertIdle();
        $connection = $this->redis->connection($name);
        if (!$connection instanceof PhpRedisConnection) {
            throw new LogicException('Realtime sessions require phpredis.');
        }

        return $connection;
    }

    private static function identity(string $key): array
    {
        return RealtimeUserKey::parse($key) ?? throw new LogicException('Malformed Reverb user identity.');
    }

    private static function socketKey(string $socket): string
    {
        return 'reverb:signed-in:'.$socket;
    }

    private static function epochKey(string $account, string $actor): string
    {
        return "reverb:epoch:{$account}:{$actor}";
    }

    private static function actorKeys(string $account, string $actor): string
    {
        return "reverb:actor:{$account}:{$actor}";
    }
}
