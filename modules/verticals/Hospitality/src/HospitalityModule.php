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

/**
 * Pure Ring 1 composition root for the native Hospitality PMS vertical (`app:hospitality`).
 */
final readonly class HospitalityModule implements VerticalModule
{
    public function __construct(
        private HospitalityEntityTypeContributor $entityTypes = new HospitalityEntityTypeContributor(),
        private HospitalityPermissionCatalog $permissions = new HospitalityPermissionCatalog(),
        private HospitalitySettingsContributor $settings = new HospitalitySettingsContributor(),
        private HospitalityLifecycleHook $lifecycle = new HospitalityLifecycleHook(),
    ) {}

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
