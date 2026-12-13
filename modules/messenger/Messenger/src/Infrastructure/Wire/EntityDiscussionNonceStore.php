<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Messenger\Infrastructure\Wire;

use FlexChassis\Wire\Signing\NonceReplayStoreInterface;
use Illuminate\Contracts\Cache\Factory;
use InvalidArgumentException;

final readonly class EntityDiscussionNonceStore implements NonceReplayStoreInterface
{
    public function __construct(private Factory $cache) {}

    public function claimOnce(string $namespace, string $nonce, int $ttlMs): bool
    {
        // Keep the existing per-issuer cache keys during rolling upgrades.
        if (!str_starts_with($namespace, 'messenger:') || $namespace === 'messenger:' || $nonce === '' || $ttlMs < 1) {
            throw new InvalidArgumentException('Invalid Messenger nonce namespace or lifetime.');
        }
        $issuer = substr($namespace, strlen('messenger:'));

        return $this->cache->store('central')->add('msg:entity-wire:'.$issuer.':'.$nonce, true, (int) ceil($ttlMs / 1000));
    }
}
