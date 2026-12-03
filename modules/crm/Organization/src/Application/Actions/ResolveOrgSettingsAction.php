<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Organization\Application\Actions;

use FlexCrm\Modules\Organization\Application\Ports\OrgSettingsRepositoryPort;
use FlexCrm\Modules\Organization\Application\Ports\OrgTransactionPort;
use FlexCrm\Modules\Organization\Application\Ports\SettingManifestDefaultsPort;
use FlexCrm\Modules\Organization\Application\Ports\SettingsCachePort;
use FlexCrm\Modules\Organization\Application\Ports\SettingsCipherPort;
use FlexCrm\Modules\Organization\Application\Services\OrgSettingsScopeGuard;
use FlexCrm\Modules\Organization\Contracts\Data\ResolvedSetting;
use FlexCrm\Modules\Organization\Contracts\Exceptions\OrgValidationException;
use FlexCrm\Modules\Organization\Domain\OrgIdentifier;
use FlexCrm\Modules\Organization\Domain\SettingKey;
use FlexCrm\Modules\Organization\Domain\SettingScopeLevel;
use FlexCrm\Modules\Organization\Domain\SettingsCascadeResolver;

final readonly class ResolveOrgSettingsAction
{
    public function __construct(
        private OrgTransactionPort $tx,
        private OrgSettingsRepositoryPort $settings,
        private SettingsCipherPort $cipher,
        private SettingsCachePort $cache,
        private SettingManifestDefaultsPort $manifestDefaults,
        private SettingsCascadeResolver $resolver = new SettingsCascadeResolver(),
    ) {}

    public function execute(
        string $accountId,
        string $settingKey,
        ?string $companyId = null,
        ?string $userId = null,
    ): ?ResolvedSetting {
        $aid = OrgIdentifier::assertUuid($accountId, 'account_id');
        $key = SettingKey::validateKey($settingKey);
        $cid = $companyId !== null ? OrgIdentifier::assertUuid($companyId, 'company_id') : null;
        $uid = $userId !== null ? OrgIdentifier::assertUuid($userId, 'user_id') : null;

        if ($uid !== null && $cid === null) {
            throw new OrgValidationException('User-level settings lookup requires company_id.');
        }

        $read = function () use ($aid, $key, $cid, $uid): ?ResolvedSetting {
            OrgSettingsScopeGuard::assertReadable($this->tx->scope(), $aid, $cid, $uid);
            $entries = $this->settings->findCascadeEntries($key, $cid, $uid);

            return $this->resolver->resolve(
                $key,
                $this->decode($entries['user'], $aid, SettingScopeLevel::User->value, $cid, $uid, $key),
                $this->decode($entries['company'], $aid, SettingScopeLevel::Company->value, $cid, null, $key),
                $this->decode($entries['account'], $aid, SettingScopeLevel::Account->value, null, null, $key),
                $this->manifestDefaults->defaultFor($key),
            );
        };

        if ($this->tx->isActive()) {
            return $this->tx->run($read);
        }

        $this->tx->run(fn () => OrgSettingsScopeGuard::assertReadable($this->tx->scope(), $aid, $cid, $uid));
        $cached = $this->cache->get($aid, $key, $cid, $uid);
        if ($cached['hit']) {
            return $cached['setting'];
        }

        $resolved = $this->tx->run($read);
        $this->cache->put($cached['cacheKey'], $resolved);

        return $resolved;
    }

    /**
     * @param  array{value: mixed, is_sensitive: bool}|null  $entry
     * @return array{value: mixed, is_sensitive: bool}|null
     */
    private function decode(
        ?array $entry,
        string $accountId,
        string $scopeLevel,
        ?string $companyId,
        ?string $userId,
        string $settingKey,
    ): ?array {
        if ($entry === null || !$entry['is_sensitive']) {
            return $entry;
        }
        if (!is_array($entry['value'])) {
            throw new OrgValidationException('Corrupted sensitive setting envelope.');
        }

        return [
            'value' => $this->cipher->decrypt($entry['value'], $accountId, $scopeLevel, $companyId, $userId, $settingKey),
            'is_sensitive' => true,
        ];
    }
}
