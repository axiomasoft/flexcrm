<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Settings\Application\Actions;

use FlexCrm\Sdk\Settings\SettingsScopeLevel;

final readonly class SetSettingOverrideOutput
{
    public function __construct(
        public string $overrideId,
        public string $settingKey,
        public SettingsScopeLevel $scopeLevel,
        public string $scopeRef,
        public ?string $deptPath,
        public bool $lockedByParent,
        public int $version,
        public bool $isSecret,
        public int $cacheEpoch,
    ) {}
}
