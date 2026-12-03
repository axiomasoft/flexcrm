<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Settings\Application\Actions;

use FlexCrm\Sdk\Settings\SettingsScopeLevel;

final readonly class ResetSettingOverrideOutput
{
    public function __construct(
        public string $settingKey,
        public SettingsScopeLevel $scopeLevel,
        public bool $deleted,
        public int $cacheEpoch,
    ) {}
}
