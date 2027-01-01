<?php

declare(strict_types=1);

namespace FlexCrm\Sdk\Settings;

use Flex\Sdk\Settings\SettingsScopeHierarchy;

/** The enum defines both the database ordinals and the public order of scopes. */
final readonly class CrmSettingsHierarchy implements SettingsScopeHierarchy
{
    /** @var non-empty-array<string, int> */
    private array $rank;

    public function __construct()
    {
        $rank = [];
        foreach (SettingsScopeLevel::cases() as $scope) {
            $rank[strtolower($scope->name)] = $scope->value;
        }
        $this->rank = $rank;
    }

    public function levels(): array
    {
        return array_keys($this->rank);
    }

    public function defaultLevel(): string
    {
        return strtolower(SettingsScopeLevel::GLOBAL->name);
    }

    public function canOverride(string $level, string $target): bool
    {
        return isset($this->rank[$level], $this->rank[$target])
            && $this->rank[$level] >= $this->rank[$target];
    }
}
