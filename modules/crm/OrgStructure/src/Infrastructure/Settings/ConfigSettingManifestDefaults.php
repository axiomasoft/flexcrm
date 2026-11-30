<?php

declare(strict_types=1);

namespace FlexCrm\Modules\OrgStructure\Infrastructure\Settings;

use FlexCrm\Modules\OrgStructure\Application\Ports\SettingManifestDefaultsPort;

final readonly class ConfigSettingManifestDefaults implements SettingManifestDefaultsPort
{
    /** @var array<string, mixed> */
    private const array BUILTIN_DEFAULTS = [
        'locale' => 'ru',
        'timezone' => 'Europe/Moscow',
    ];

    /**
     * @param  array<string, mixed>  $overrides
     */
    public function __construct(
        private array $overrides = [],
    ) {}

    /**
     * @return array{has_default: bool, value: mixed}
     */
    public function defaultFor(string $settingKey): array
    {
        $defaults = array_replace(self::BUILTIN_DEFAULTS, $this->overrides);
        if (!array_key_exists($settingKey, $defaults)) {
            return ['has_default' => false, 'value' => null];
        }

        return ['has_default' => true, 'value' => $defaults[$settingKey]];
    }
}
