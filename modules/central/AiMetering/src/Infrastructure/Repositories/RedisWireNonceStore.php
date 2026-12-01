<?php

declare(strict_types=1);

namespace FlexCrm\Modules\AiMetering\Infrastructure\Repositories;

use FlexCrm\Modules\AiMetering\Application\Ports\WireNonceStore;
use Illuminate\Redis\Connections\PhpRedisConnection;
use Illuminate\Redis\RedisManager;

final readonly class RedisWireNonceStore implements WireNonceStore
{
    public function __construct(private RedisManager $redis) {}

    public function claim(string $nonce): bool
    {
        $redis = $this->redis->connection('central');
        $key = 'ai-metering:nonce:'.$nonce;

        return (bool) ($redis instanceof PhpRedisConnection
            ? $redis->set($key, '1', 'EX', 65, 'NX')
            : $redis->command('set', [$key, '1', 'EX', 65, 'NX']));
    }
}
