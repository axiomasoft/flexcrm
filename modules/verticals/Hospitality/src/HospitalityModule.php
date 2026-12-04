<?php

declare(strict_types=1);

namespace FlexCrm\Verticals\Hospitality;

use FlexCrm\Sdk\Access\PermissionCatalogContributor;
use FlexCrm\Sdk\Settings\ModuleSettingsContributor;
use FlexCrm\Sdk\Verticals\VerticalEntityTypeContributor;
use FlexCrm\Sdk\Verticals\VerticalLifecycleHook;
use FlexCrm\Sdk\Verticals\VerticalModule;
use FlexCrm\Verticals\Hospitality\Infrastructure\Sdk\HospitalityEntityTypeContributor;
use FlexCrm\Verticals\Hospitality\Infrastructure\Sdk\HospitalityLifecycleHook;
use FlexCrm\Verticals\Hospitality\Infrastructure\Sdk\HospitalityPermissionCatalog;
use FlexCrm\Verticals\Hospitality\Infrastructure\Sdk\HospitalitySettingsContributor;
use Packman\Modules\Contracts\Definition\ModuleDefinition;
use Packman\Modules\Data\Lifecycle\ModuleManifest;

/**
 * Pure Ring 1 composition root for the native Hospitality PMS vertical (`app:hospitality`).
 */
final class HospitalityModule extends ModuleDefinition implements VerticalModule
{
    public function __construct(
        private readonly HospitalityEntityTypeContributor $entityTypes = new HospitalityEntityTypeContributor(),
        private readonly HospitalityPermissionCatalog $permissions = new HospitalityPermissionCatalog(),
        private readonly HospitalitySettingsContributor $settings = new HospitalitySettingsContributor(),
        private readonly HospitalityLifecycleHook $lifecycle = new HospitalityLifecycleHook(),
    ) {}

    public function manifest(): ModuleManifest
    {
        return ModuleManifest::make('flexcrm/vertical-hospitality')
            ->title('Hospitality')
            ->tablePrefix('htl');
    }

    public function manifestPath(): string
    {
        return 'modules/verticals/Hospitality/manifest/app-manifest.v2.json';
    }

    public function slug(): string
    {
        return 'hospitality';
    }

    public function entityTypes(): VerticalEntityTypeContributor
    {
        return $this->entityTypes;
    }

    public function permissions(): PermissionCatalogContributor
    {
        return $this->permissions;
    }

    public function settings(): ModuleSettingsContributor
    {
        return $this->settings;
    }

    public function lifecycle(): VerticalLifecycleHook
    {
        return $this->lifecycle;
    }
}
