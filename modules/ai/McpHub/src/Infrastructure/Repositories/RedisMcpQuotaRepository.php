<?php

declare(strict_types=1);

namespace FlexCrm\Modules\McpHub\Infrastructure\Repositories;

use FlexCrm\Modules\McpHub\Contracts\McpPrincipal;
use FlexCrm\Modules\McpHub\Contracts\McpQuotaRepository;
use Illuminate\Contracts\Redis\Factory;
use Illuminate\Redis\Connections\PhpRedisConnection;
use Illuminate\Redis\Connections\PredisConnection;
use RuntimeException;

final readonly class RedisMcpQuotaRepository implements McpQuotaRepository
{
    private const string ADMIT = <<<'LUA'
        local clock = redis.call('TIME')
        local now = clock[1] * 1000000 + clock[2]
        local retry = 0

        for i, key in ipairs(KEYS) do
            local window = tonumber(ARGV[i * 2])
            local limit = tonumber(ARGV[i * 2 + 1])
            redis.call('ZREMRANGEBYSCORE', key, '-inf', now - window)
            if redis.call('ZCARD', key) >= limit then
                local first = redis.call('ZRANGE', key, 0, 0, 'WITHSCORES')
                retry = math.max(retry, math.ceil((first[2] + window - now) / 1000000))
            end
        end

        if retry > 0 then return retry end

        for i, key in ipairs(KEYS) do
            redis.call('ZADD', key, now, ARGV[1])
            redis.call('EXPIRE', key, tonumber(ARGV[i * 2]) / 1000000)
        end
        return 0
        LUA;

    public function __construct(private Factory $redis, private string $connection) {}

    public function admit(McpPrincipal $principal, bool $isToolCall): ?int
    {
        $tag = 'flexcrm:mcp:{'.$principal->identity->accountId.'}';
        $actor = hash('sha256', implode(':', [
            $principal->actorKind, $principal->identity->actorId, $principal->delegationRunId ?? '',
        ]));
        $keys = [$tag.':ai.mcp_calls_per_hour', $tag.':'.$actor.':ai.mcp_calls_per_hour'];
        $windows = [3_600_000_000, 1_000, 3_600_000_000, 1_000];
        if ($isToolCall) {
            $keys[] = $tag.':ai.tool_calls_per_day';
            $keys[] = $tag.':'.$actor.':ai.tool_calls_per_day';
            array_push($windows, 86_400_000_000, 5_000, 86_400_000_000, 5_000);
        }
        $connection = $this->redis->connection($this->connection);
        $arguments = [...$keys, bin2hex(random_bytes(16)), ...$windows];
        $retry = match (true) {
            $connection instanceof PhpRedisConnection => $connection->eval(self::ADMIT, count($keys), ...$arguments),
            $connection instanceof PredisConnection => $connection->command('eval', [self::ADMIT, count($keys), ...$arguments]),
            default => throw new RuntimeException('Invalid MCP quota connection.'),
        };
        if (!is_int($retry) || $retry < 0) {
            throw new RuntimeException('Invalid MCP quota response.');
        }

        return $retry === 0 ? null : $retry;
    }
}
