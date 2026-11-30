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

    /**
     * @return array{hit: bool, setting: ?ResolvedSetting}
     */
    public function get(string $accountId, string $settingKey, ?string $companyId, ?string $userId): array
    {
        $cached = $this->store->get($this->resolvedCacheKey($accountId, $settingKey, $companyId, $userId));
        if (!is_array($cached) || !array_key_exists('found', $cached)) {
            return ['hit' => false, 'setting' => null];
        }

        if ($cached['found'] !== true) {
            return ['hit' => true, 'setting' => null];
        }

        return [
            'hit' => true,
            'setting' => new ResolvedSetting(
                key: (string) $cached['key'],
                value: $cached['value'],
                resolvedFromScope: (string) $cached['scope'],
                isSensitive: (bool) $cached['sensitive'],
            ),
        ];
    }

    public function put(string $accountId, string $settingKey, ?string $companyId, ?string $userId, ?ResolvedSetting $setting): void
    {
        $payload = $setting === null
            ? ['found' => false]
            : [
                'found' => true,
                'key' => $setting->key,
                'value' => $setting->value,
                'scope' => $setting->resolvedFromScope,
                'sensitive' => $setting->isSensitive,
            ];

        $this->store->put(
            $this->resolvedCacheKey($accountId, $settingKey, $companyId, $userId),
            $payload,
            $this->ttlSeconds,
        );
    }

    public function invalidateKey(string $accountId, string $settingKey, ?string $companyId, ?string $userId): void
    {
        if ($companyId === null && $userId === null) {
            $this->store->put(self::accountEpochKey($accountId, $settingKey), bin2hex(random_bytes(8)), $this->ttlSeconds);

            return;
        }

        if ($companyId !== null && $userId === null) {
            $this->store->put(self::companyEpochKey($accountId, $companyId, $settingKey), bin2hex(random_bytes(8)), $this->ttlSeconds);

            return;
        }

        $this->store->forget($this->resolvedCacheKey($accountId, $settingKey, $companyId, $userId));
    }

    public static function cacheKey(
        string $accountId,
        string $settingKey,
        ?string $companyId,
        ?string $userId,
        string $accountEpoch = '0',
        string $companyEpoch = '0',
    ): string {
        return sprintf(
            'org:settings:v1:%s:a%s:c%s:%s:%s:%s',
            $accountId,
            $accountEpoch,
            $companyEpoch,
            $companyId ?? 'none',
            $userId ?? 'none',
            $settingKey,
        );
    }

    private function resolvedCacheKey(string $accountId, string $settingKey, ?string $companyId, ?string $userId): string
    {
        $rawAccount = $this->store->get(self::accountEpochKey($accountId, $settingKey));
        $accountEpoch = is_string($rawAccount) && $rawAccount !== '' ? $rawAccount : '0';

        $companyEpoch = '0';
        if ($companyId !== null) {
            $rawCompany = $this->store->get(self::companyEpochKey($accountId, $companyId, $settingKey));
            $companyEpoch = is_string($rawCompany) && $rawCompany !== '' ? $rawCompany : '0';
        }

        return self::cacheKey($accountId, $settingKey, $companyId, $userId, $accountEpoch, $companyEpoch);
    }

    private static function accountEpochKey(string $accountId, string $settingKey): string
    {
        return sprintf('org:settings:aepoch:v1:%s:%s', $accountId, $settingKey);
    }

    private static function companyEpochKey(string $accountId, string $companyId, string $settingKey): string
    {
        return sprintf('org:settings:cepoch:v1:%s:%s:%s', $accountId, $companyId, $settingKey);
    }
}
