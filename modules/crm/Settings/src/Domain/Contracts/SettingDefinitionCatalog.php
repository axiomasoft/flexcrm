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

    /**
     * Keyset page of the merged catalog. `$limit` is the page size, not a scan of the whole table.
     *
     * @return array{items: list<SettingDefinition>, has_more: bool}
     */
    public function page(?string $modulePrefix, ?string $afterKey, int $limit): array;

    /**
     * Module prefix counts without loading schemas or default values.
     *
     * @return array<string, int>
     */
    public function moduleCounts(?string $filterPrefix = null): array;

    public function find(string $key): ?SettingDefinition;

    /**
     * @param iterable<ModuleSettingsContributor> $contributors
     */
    public function syncContributors(iterable $contributors): void;
}
