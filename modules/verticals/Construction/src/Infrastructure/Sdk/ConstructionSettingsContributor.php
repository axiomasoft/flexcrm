<?php

declare(strict_types=1);

namespace FlexCrm\Verticals\Construction\Infrastructure\Sdk;

use FlexCrm\Sdk\Settings\ModuleSettingsContributor;
use FlexCrm\Sdk\Settings\SettingDefinition;
use FlexCrm\Sdk\Settings\SettingsScopeLevel;

/**
 * Declarative Construction vertical settings validated against JSON Schema Draft 2020-12 (`ADR-N13`).
 */
final readonly class ConstructionSettingsContributor implements ModuleSettingsContributor
{
    public function settings(): array
    {
        return [
            new SettingDefinition(
                key: 'construction.default_vat_rate_code',
                jsonSchema202012: [
                    '$schema' => 'https://json-schema.org/draft/2020-12/schema',
                    'type' => 'string',
                    'enum' => ['vat_22', 'vat_10', 'vat_0', 'vat_exempt_149_2_26', 'usn_no_vat', 'usn_vat_5', 'usn_vat_7'],
                ],
                defaultValue: 'vat_22',
                minEditableLevel: SettingsScopeLevel::ACCOUNT,
                maxOverrideLevel: SettingsScopeLevel::COMPANY,
            ),
            new SettingDefinition(
                key: 'construction.ks2_statutory_retention_days',
                jsonSchema202012: [
                    '$schema' => 'https://json-schema.org/draft/2020-12/schema',
                    'type' => 'integer',
                    'minimum' => 1825,
                    'maximum' => 36500,
                ],
                defaultValue: 1825,
                minEditableLevel: SettingsScopeLevel::ACCOUNT,
                maxOverrideLevel: SettingsScopeLevel::COMPANY,
            ),
            new SettingDefinition(
                key: 'construction.require_421pr_for_ks2',
                jsonSchema202012: [
                    '$schema' => 'https://json-schema.org/draft/2020-12/schema',
                    'type' => 'boolean',
                ],
                defaultValue: true,
                minEditableLevel: SettingsScopeLevel::ACCOUNT,
                maxOverrideLevel: SettingsScopeLevel::COMPANY,
            ),
            new SettingDefinition(
                key: 'construction.edo_format_code',
                jsonSchema202012: [
                    '$schema' => 'https://json-schema.org/draft/2020-12/schema',
                    'type' => 'string',
                    'enum' => ['fns_691_ks2'],
                ],
                defaultValue: 'fns_691_ks2',
                minEditableLevel: SettingsScopeLevel::ACCOUNT,
                maxOverrideLevel: SettingsScopeLevel::COMPANY,
            ),
        ];
    }
}
