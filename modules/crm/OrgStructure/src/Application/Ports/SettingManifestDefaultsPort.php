<?php

declare(strict_types=1);

namespace FlexCrm\Modules\OrgStructure\Application\Ports;

interface SettingManifestDefaultsPort
{
    /**
     * @return array{has_default: bool, value: mixed}
     */
    public function defaultFor(string $settingKey): array;
}
