<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Settings\Application\Actions;

use FlexCrm\Sdk\Settings\SettingsScopeLevel;

final readonly class SetSettingOverrideInput
{
    public function __construct(
        public string $settingKey,
        public SettingsScopeLevel $scopeLevel,
        public string $valueJson,
        public ?string $scopeRef = null,
        public ?string $departmentId = null,
        public ?string $deptPath = null,
        public ?string $targetRoleId = null,
        public ?string $targetUserId = null,
        public bool $lockedByParent = false,
        public ?int $expectedVersion = null,
    ) {}

    #[\NoDiscard]
    public static function fromValue(
        string $settingKey,
        SettingsScopeLevel $scopeLevel,
        mixed $value,
        ?string $scopeRef = null,
        ?string $departmentId = null,
        ?string $deptPath = null,
        ?string $targetRoleId = null,
        ?string $targetUserId = null,
        bool $lockedByParent = false,
        ?int $expectedVersion = null,
    ): self {
        return new self(
            settingKey: $settingKey,
            scopeLevel: $scopeLevel,
            valueJson: json_encode($value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
            scopeRef: $scopeRef,
            departmentId: $departmentId,
            deptPath: $deptPath,
            targetRoleId: $targetRoleId,
            targetUserId: $targetUserId,
            lockedByParent: $lockedByParent,
            expectedVersion: $expectedVersion,
        );
    }
}
