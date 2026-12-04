<?php

declare(strict_types=1);

namespace FlexCrm\Sdk\Verticals;

use FlexCrm\Sdk\Access\PermissionCatalogContributor;
use FlexCrm\Sdk\Settings\ModuleSettingsContributor;

/**
 * Pure Ring 1 composition role contract for first-party native vertical modules (zero inheritance).
 */
interface VerticalModule
{
    public function manifestPath(): string;

    public function slug(): string;

    public function entityTypes(): VerticalEntityTypeContributor;

    public function permissions(): PermissionCatalogContributor;

    public function settings(): ModuleSettingsContributor;

    public function lifecycle(): VerticalLifecycleHook;
}
