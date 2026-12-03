<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Settings\Application\Services;

use FlexCrm\Modules\Settings\Application\Queries\ResolveEffectiveSettingInput;
use FlexCrm\Modules\Settings\Application\Queries\ResolveEffectiveSettingQuery;
use FlexCrm\Modules\Settings\Domain\Contracts\EffectiveSettingsCache;
use FlexCrm\Sdk\Operations\OperationContext;

/**
 * Manages atomic Redis epoch invalidation (`{cfg:<accountId>}:epoch` via `INCR`)
 * and warm-up of hot account settings strictly outside PostgreSQL transactions (`S04`, zero PG `LISTEN/NOTIFY`).
 */
final readonly class SettingsWarmupService
{
    public function __construct(
        private EffectiveSettingsCache $cache,
    ) {}

    public function bumpAccountEpoch(string $accountId): int
    {
        return $this->cache->invalidateAccount($accountId);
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
