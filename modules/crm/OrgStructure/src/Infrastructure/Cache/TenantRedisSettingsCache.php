<?php

declare(strict_types=1);

namespace FlexCrm\Modules\OrgStructure\Infrastructure\Cache;

use FlexCrm\Modules\OrgStructure\Application\Ports\SettingsCachePort;
use FlexCrm\Modules\OrgStructure\Contracts\Data\ResolvedSetting;
use Illuminate\Contracts\Cache\Repository as CacheRepository;

final readonly class TenantRedisSettingsCache implements SettingsCachePort
{
    private const int DEFAULT_TTL_SECONDS = 300;

    public function __construct(
        private CacheRepository $store,
        private int $ttlSeconds = self::DEFAULT_TTL_SECONDS,
    ) {}

    /** @return array{hit: bool, setting: ?ResolvedSetting, cacheKey: string} */
    public function get(string $accountId, string $settingKey, ?string $companyId, ?string $userId): array
    {
        $generation = $this->store->get(self::generationKey($accountId, $settingKey), '0');
        $cacheKey = sprintf('org:settings:v2:%s:%s:%s:%s:%s', $accountId, $settingKey, $generation, $companyId ?? 'none', $userId ?? 'none');
        $cached = $this->store->get($cacheKey);
        if (!is_array($cached) || !isset($cached['found'])) {
            return ['hit' => false, 'setting' => null, 'cacheKey' => $cacheKey];
        }

        if ($cached['found'] === true) {
            if (($cached['sensitive'] ?? false) === true
                || !array_key_exists('value', $cached)
                || !is_string($cached['scope'] ?? null)
                || $cached['scope'] === '') {
                return ['hit' => false, 'setting' => null, 'cacheKey' => $cacheKey];
            }

            $setting = new ResolvedSetting($settingKey, $cached['value'], $cached['scope'], isSensitive: false);
        } else {
            $setting = null;
        }

        return ['hit' => true, 'setting' => $setting, 'cacheKey' => $cacheKey];
    }

    public function put(string $cacheKey, ?ResolvedSetting $setting): void
    {
        if ($setting?->isSensitive) {
            return;
        }

        $payload = $setting === null
            ? ['found' => false]
            : ['found' => true, 'value' => $setting->value, 'scope' => $setting->resolvedFromScope];

        $this->store->put($cacheKey, $payload, $this->ttlSeconds);
    }

    public function invalidateKey(string $accountId, string $settingKey): void
    {
        // A miss captures its generation before reading PostgreSQL. A later commit
        // invalidates that generation even if the older reader fills it afterwards.
        $this->store->forever(self::generationKey($accountId, $settingKey), bin2hex(random_bytes(16)));
    }

    private static function generationKey(string $accountId, string $settingKey): string
    {
        return sprintf('org:settings:generation:v2:%s:%s', $accountId, $settingKey);
    }
}
