<?php

declare(strict_types=1);

namespace FlexCrm\Central\Providers;

use FlexChassis\Wire\Signing\NonceReplayStoreInterface;
use FlexChassis\Wire\Signing\RedisNonceReplayStore;
use Illuminate\Contracts\Redis\Factory;
use Redis;
use RuntimeException;

final readonly class CentralWireNonceStore implements NonceReplayStoreInterface
{
    public function __construct(private Factory $redis) {}

    public function claimOnce(string $namespace, string $nonce, int $ttlMs): bool
    {
        // Open Redis only after Wire has authenticated the caller and checked its deadline.
        $client = $this->redis->connection('central')->client();
        if (!$client instanceof Redis) {
            throw new RuntimeException('The Central Wire nonce store requires phpredis.');
        }
        $store = new RedisNonceReplayStore($client);

        return $store->claimOnce($namespace, $nonce, $ttlMs);
    }
}
