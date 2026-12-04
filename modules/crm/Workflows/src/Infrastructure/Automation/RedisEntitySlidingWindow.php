<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Workflows\Infrastructure\Automation;

use Closure;
use FlexCrm\Modules\Workflows\Domain\ValueObjects\CausationEnvelope;

/**
 * Barrier 3: Redis per-entity sliding window blocking `> 20` automation dispatches within `60s`
 * using key `rl:auto:ent:{account_id}:{entity_ref}`.
 */
final class RedisEntitySlidingWindow
{
    public const int MAX_EVENTS_PER_WINDOW = 20;

    public const int WINDOW_SECONDS = 60;

    /** @var array<string, list<int>> */
    private array $localBuckets = [];

    /**
     * @param (Closure(string, int, int, int): bool)|null $redisEvaluator
     */
    public function __construct(
        private readonly int $maxEvents = self::MAX_EVENTS_PER_WINDOW,
        private readonly int $windowSeconds = self::WINDOW_SECONDS,
        private readonly ?Closure $redisEvaluator = null,
    ) {}

    #[\NoDiscard]
    public static function key(string $accountId, string $entityRef): string
    {
        $validEntityRef = CausationEnvelope::assertEntityRef($entityRef);

        return sprintf('rl:auto:ent:%s:%s', $accountId, $validEntityRef);
    }

    #[\NoDiscard]
    public function allow(string $accountId, string $entityRef, ?int $nowEpochSeconds = null): bool
    {
        $key = self::key($accountId, $entityRef);
        $now = $nowEpochSeconds ?? time();

        if ($this->redisEvaluator !== null) {
            return (bool) ($this->redisEvaluator)($key, $now, $this->windowSeconds, $this->maxEvents);
        }

        $cutoff = $now - $this->windowSeconds;
        $timestamps = array_values(array_filter(
            $this->localBuckets[$key] ?? [],
            static fn (int $ts): bool => $ts > $cutoff,
        ));

        if (count($timestamps) >= $this->maxEvents) {
            $this->localBuckets[$key] = $timestamps;

            return false;
        }

        $timestamps[] = $now;
        $this->localBuckets[$key] = $timestamps;

        return true;
    }

    #[\NoDiscard]
    public function currentCount(string $accountId, string $entityRef, ?int $nowEpochSeconds = null): int
    {
        $key = self::key($accountId, $entityRef);
        $now = $nowEpochSeconds ?? time();
        $cutoff = $now - $this->windowSeconds;

        return count(array_filter(
            $this->localBuckets[$key] ?? [],
            static fn (int $ts): bool => $ts > $cutoff,
        ));
    }
}
