<?php

declare(strict_types=1);

namespace FlexCrm\Modules\OrgStructure\Application\Ports;

use FlexCrm\Modules\OrgStructure\Contracts\Data\ResolvedSetting;

interface SettingsCachePort
{
    /**
     * @return array{hit: bool, setting: ?ResolvedSetting}
     */
    public function get(string $accountId, string $settingKey, ?string $companyId, ?string $userId): array;

    public function put(string $accountId, string $settingKey, ?string $companyId, ?string $userId, ?ResolvedSetting $setting): void;

    public function invalidateKey(string $accountId, string $settingKey, ?string $companyId, ?string $userId): void;
}
