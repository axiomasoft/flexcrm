<?php

declare(strict_types=1);

namespace FlexCrm\Verticals\Hospitality\Infrastructure\Sdk;

use FlexCrm\Sdk\Settings\ModuleSettingsContributor;
use FlexCrm\Sdk\Settings\SettingDefinition;
use FlexCrm\Sdk\Settings\SettingsScopeLevel;

/**
 * Declares Hospitality PMS configuration settings (`ADR-N13`).
 */
final readonly class HospitalitySettingsContributor implements ModuleSettingsContributor
{
    /**
     * @return list<SettingDefinition>
     */
    public function settings(): array
    {
        return [
            new SettingDefinition(
                key: 'hospitality.default_currency',
                jsonSchema202012: [
                    'type' => 'string',
                    'pattern' => '^[A-Z]{3}$',
                ],
                defaultValue: 'RUB',
                minEditableLevel: SettingsScopeLevel::ACCOUNT,
                maxOverrideLevel: SettingsScopeLevel::COMPANY,
            ),
            new SettingDefinition(
                key: 'hospitality.default_checkin_time',
                jsonSchema202012: [
                    'type' => 'string',
                    'pattern' => '^([01][0-9]|2[0-3]):[0-5][0-9]:[0-5][0-9]$',
                ],
                defaultValue: '14:00:00',
                minEditableLevel: SettingsScopeLevel::ACCOUNT,
                maxOverrideLevel: SettingsScopeLevel::COMPANY,
            ),
            new SettingDefinition(
                key: 'hospitality.default_checkout_time',
                jsonSchema202012: [
                    'type' => 'string',
                    'pattern' => '^([01][0-9]|2[0-3]):[0-5][0-9]:[0-5][0-9]$',
                ],
                defaultValue: '12:00:00',
                minEditableLevel: SettingsScopeLevel::ACCOUNT,
                maxOverrideLevel: SettingsScopeLevel::COMPANY,
            ),
            new SettingDefinition(
                key: 'hospitality.statutory_retention_days',
                jsonSchema202012: [
                    'type' => 'integer',
                    'minimum' => 1825,
                ],
                defaultValue: 1825,
                minEditableLevel: SettingsScopeLevel::SYSTEM,
                maxOverrideLevel: SettingsScopeLevel::ACCOUNT,
            ),
        ];
    }
}
