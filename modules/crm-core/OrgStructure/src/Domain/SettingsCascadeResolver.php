<?php

declare(strict_types=1);

namespace FlexCrm\Modules\OrgStructure\Domain;

use FlexCrm\Modules\OrgStructure\Contracts\Data\ResolvedSetting;

/**
 * Pure settings precedence resolver: user -> company -> account -> manifest.
 */
final class SettingsCascadeResolver
{
    /**
     * @param  array{value: mixed, is_sensitive: bool}|null  $userEntry
     * @param  array{value: mixed, is_sensitive: bool}|null  $companyEntry
     * @param  array{value: mixed, is_sensitive: bool}|null  $accountEntry
     * @param  array{value: mixed, has_default: bool}  $manifestEntry
     */
    public function resolve(
        string $settingKey,
        ?array $userEntry,
        ?array $companyEntry,
        ?array $accountEntry,
        array $manifestEntry,
    ): ?ResolvedSetting {
        if ($userEntry !== null) {
            return new ResolvedSetting(
                key: $settingKey,
                value: $userEntry['value'],
                resolvedFromScope: SettingScopeLevel::User->value,
                isSensitive: $userEntry['is_sensitive'],
            );
        }

        if ($companyEntry !== null) {
            return new ResolvedSetting(
                key: $settingKey,
                value: $companyEntry['value'],
                resolvedFromScope: SettingScopeLevel::Company->value,
                isSensitive: $companyEntry['is_sensitive'],
            );
        }

        if ($accountEntry !== null) {
            return new ResolvedSetting(
                key: $settingKey,
                value: $accountEntry['value'],
                resolvedFromScope: SettingScopeLevel::Account->value,
                isSensitive: $accountEntry['is_sensitive'],
            );
        }

        if ($manifestEntry['has_default']) {
            return new ResolvedSetting(
                key: $settingKey,
                value: $manifestEntry['value'],
                resolvedFromScope: 'manifest',
                isSensitive: false,
            );
        }

        return null;
    }
}
