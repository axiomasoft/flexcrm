<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Settings\Application\Services;

use Closure;
use FlexCrm\Modules\Settings\Application\Queries\ResolveEffectiveSettingInput;
use FlexCrm\Modules\Settings\Application\Queries\ResolveEffectiveSettingQuery;
use FlexCrm\Modules\Settings\Domain\Contracts\EffectiveSettingsCache;
use FlexCrm\Sdk\Operations\OperationContext;

/**
 * Manages atomic Redis epoch invalidation (`{cfg:<accountId>}:epoch` via `INCR`)
 * and warm-up of hot account settings strictly outside PostgreSQL transactions (`S04`, zero PG `LISTEN/NOTIFY`).
 */
final class SettingsWarmupService
{
    /** @var list<Closure(): void> */
    private array $deferredEpochBumps = [];

    /**
     * @param (Closure(Closure(): void, Closure(Closure(): void): void): void)|null $afterCommitScheduler
     */
    public function __construct(
        private readonly EffectiveSettingsCache $cache,
        private readonly ?Closure $afterCommitScheduler = null,
    ) {}

    public function bumpAccountEpoch(string $accountId): int
    {
        return $this->cache->invalidateAccount($accountId);
    }

    /**
     * Bumps the account cache epoch immediately when outside any open DB transaction,
     * or defers the Redis write strictly until after transaction commit (`S04`).
     *
     * Returns the new epoch when bumped synchronously, or `0` when deferred post-commit.
     */
    public function bumpAccountEpochAfterCommit(string $accountId): int
    {
        if ($this->afterCommitScheduler === null) {
            return $this->bumpAccountEpoch($accountId);
        }

        $newEpoch = 0;
        $work = function () use ($accountId, &$newEpoch): void {
            $newEpoch = $this->bumpAccountEpoch($accountId);
        };
        $defer = function (Closure $pending): void {
            $this->deferredEpochBumps[] = $pending;
        };

        ($this->afterCommitScheduler)($work, $defer);

        return $newEpoch;
    }

    public function flushDeferredEpochBumps(): int
    {
        $pending = $this->deferredEpochBumps;
        $this->deferredEpochBumps = [];

        $flushed = 0;
        foreach ($pending as $work) {
            $work();
            ++$flushed;
        }

        return $flushed;
    }

    public function discardDeferredEpochBumps(): void
    {
        $this->deferredEpochBumps = [];
    }

    public function currentAccountEpoch(string $accountId): int
    {
        return $this->cache->currentEpoch($accountId);
    }

    /**
     * Pre-warms hot setting keys into `{cfg:<accountId>}:v<epoch>:<hash>` outside any DB transaction.
     *
     * @param list<string> $hotSettingKeys
     */
    public function warmupHotKeys(
        ResolveEffectiveSettingQuery $resolverQuery,
        OperationContext $ctx,
        array $hotSettingKeys,
    ): int {
        $warmed = 0;
        foreach ($hotSettingKeys as $key) {
            if ($key === '') {
                continue;
            }
            $result = $resolverQuery->execute(new ResolveEffectiveSettingInput(settingKey: $key), $ctx);
            if ($result->settingKey === $key) {
                ++$warmed;
            }
        }

        return $warmed;
    }
}
