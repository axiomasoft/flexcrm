<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Organization\Application\Ports;

interface SettingManifestDefaults
{
    /**
     * @return array{has_default: bool, value: mixed}
     */
    public function defaultFor(string $settingKey): array;
}
