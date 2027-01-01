<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Settings\Application\Actions;

use FlexCrm\Sdk\Settings\SettingsScopeLevel;

final readonly class ResetSettingOverrideInput
{
    public function __construct(
        public string $settingKey,
        public SettingsScopeLevel $scopeLevel,
        public int $expectedVersion,
        public ?string $scopeRef = null,
        public ?string $departmentId = null,
        public ?string $deptPath = null,
        public ?string $targetRoleId = null,
        public ?string $targetUserId = null,
    ) {}
}
