<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Messenger\Infrastructure\Repositories\Omnichannel;

use FlexChassis\Runtime\ConnectionHygiene;
use FlexCrm\Modules\Messenger\Application\Ports\Omnichannel\TelegramRateLimiter;
use Illuminate\Contracts\Redis\Factory;
use Illuminate\Redis\Connections\PhpRedisConnection;
use LogicException;

final readonly class RedisTelegramRateLimiter implements TelegramRateLimiter
{
    public function __construct(private Factory $redis, private ConnectionHygiene $hygiene) {}

    public function allow(string $connector, string $chat, bool $isGroup): bool
    {
        $this->hygiene->assertIdle();
        $prefix = 'omni:tg:{'.hash('sha256', $connector).'}:';
        $chatKey = hash('sha256', $chat);
        $keys = [$prefix.'chat:'.$chatKey, $prefix.'global'];
        $intervals = [1_000_000, 33_334];
        if ($isGroup) {
            $keys[] = $prefix.'group:'.$chatKey;
            $intervals[] = 3_000_000;
        }

        $connection = $this->redis->connection('cache');
        if (!$connection instanceof PhpRedisConnection) {
            throw new LogicException('Telegram rate limiting requires the Comms phpredis connection.');
        }

        return $connection->eval(<<<'LUA'
            local time = redis.call('TIME')
            local now = tonumber(time[1]) * 1000000 + tonumber(time[2])
            local next = {}
            for i, key in ipairs(KEYS) do
                local tat = tonumber(redis.call('GET', key)) or now
                if tat > now then
                    return 0
                end
                next[i] = now + tonumber(ARGV[i])
            end
            for i, key in ipairs(KEYS) do
                redis.call('PSETEX', key, math.ceil(tonumber(ARGV[i]) / 1000), string.format('%.0f', next[i]))
            end
            return 1
            LUA, count($keys), ...array_merge($keys, $intervals)) === 1;
    }
}
