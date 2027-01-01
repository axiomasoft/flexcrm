<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Settings\Domain\Contracts;

use FlexCrm\Sdk\Settings\SettingsScopeLevel;

/**
 * @phpstan-type CachedResolvedSetting array{
 *     setting_key: string,
 *     value_json: string,
 *     effective_level: SettingsScopeLevel,
 *     effective_scope_ref: string,
 *     locked: bool,
 *     is_secret: bool
 * }
 */
interface EffectiveSettingsCache
{
    /**
     * @return CachedResolvedSetting|null
     */
    public function get(string $accountId, string $cacheKey): ?array;

    /**
     * @param CachedResolvedSetting $setting
     */
    public function put(string $accountId, string $cacheKey, array $setting, int $ttlSeconds = 300, ?int $epoch = null): void;

    public function invalidateAccount(string $accountId): int;

    public function currentEpoch(string $accountId): int;
}
