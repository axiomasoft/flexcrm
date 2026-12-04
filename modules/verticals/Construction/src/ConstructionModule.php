<?php

declare(strict_types=1);

namespace FlexCrm\Verticals\Construction;

use FlexCrm\Sdk\Access\PermissionCatalogContributor;
use FlexCrm\Sdk\Settings\ModuleSettingsContributor;
use FlexCrm\Sdk\Verticals\VerticalEntityTypeContributor;
use FlexCrm\Sdk\Verticals\VerticalLifecycleHook;
use FlexCrm\Sdk\Verticals\VerticalModule;
use FlexCrm\Verticals\Construction\Infrastructure\Sdk\ConstructionEntityTypeContributor;
use FlexCrm\Verticals\Construction\Infrastructure\Sdk\ConstructionLifecycleHook;
use FlexCrm\Verticals\Construction\Infrastructure\Sdk\ConstructionPermissionCatalog;
use FlexCrm\Verticals\Construction\Infrastructure\Sdk\ConstructionSettingsContributor;

/**
 * Reference Tier 2 native Construction vertical module using strictly pure Ring 1 composition
 * (zero `extends`, zero `Core -> Vertical`, zero `Vertical -> Vertical`).
 */
final readonly class ConstructionModule implements VerticalModule
{
    public function __construct(
        private VerticalEntityTypeContributor $entityTypeContributor = new ConstructionEntityTypeContributor(),
        private PermissionCatalogContributor $permissionCatalog = new ConstructionPermissionCatalog(),
        private ModuleSettingsContributor $settingsContributor = new ConstructionSettingsContributor(),
        private VerticalLifecycleHook $lifecycleHook = new ConstructionLifecycleHook(),
    ) {}

    public function manifestPath(): string
    {
        return dirname(__DIR__).'/manifest/app-manifest.v2.json';
    }

    public function slug(): string
    {
        return 'construction';
    }

    public function entityTypes(): VerticalEntityTypeContributor
    {
        return $this->entityTypeContributor;
    }

    public function permissions(): PermissionCatalogContributor
    {
        return $this->permissionCatalog;
    }

    public function settings(): ModuleSettingsContributor
    {
        return $this->settingsContributor;
    }

    public function lifecycle(): VerticalLifecycleHook
    {
        return $this->lifecycleHook;
    }
}
