<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Settings\Domain\Contracts;

use FlexCrm\Sdk\Settings\ModuleSettingsContributor;
use FlexCrm\Sdk\Settings\SettingDefinition;

interface SettingDefinitionCatalog
{
    /**
     * @return list<SettingDefinition>
     */
    public function all(?string $modulePrefix = null): array;

    public function find(string $key): ?SettingDefinition;

    /**
     * @param iterable<ModuleSettingsContributor> $contributors
     */
    public function syncContributors(iterable $contributors): void;
}
