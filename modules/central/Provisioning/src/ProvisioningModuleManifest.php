<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Provisioning;

use FlexCrm\Modules\Provisioning\Infrastructure\ProvisioningServiceProvider;
use FlexCrm\Sdk\CellModuleManifest;

/**
 * Declarative `Provisioning` module manifest for the `central` Control Plane cell.
 */
final readonly class ProvisioningModuleManifest implements CellModuleManifest
{
    public function moduleSlug(): string
    {
        return 'provisioning';
    }

    public function cellId(): string
    {
        return 'central';
    }

    public function homeApp(): string
    {
        return $this->cellId();
    }

    public function composerPackage(): string
    {
        return 'flexcrm/mod-provisioning';
    }

    public function ownedSchemas(): array
    {
        return ['provisioning'];
    }

    public function operationClasses(): array
    {
        return [];
    }

    public function eventConsumers(): array
    {
        return [];
    }

    public function serviceProviderClass(): string
    {
        return ProvisioningServiceProvider::class;
    }

    public function entityTypeContributors(): array
    {
        return [];
    }

    public function permissionCatalogContributors(): array
    {
        return [];
    }

    public function settingsContributors(): array
    {
        return [];
    }

    public function placements(): array
    {
        return [];
    }

    public function slotContributions(): array
    {
        return [];
    }

    public function adminAssets(): array
    {
        return [];
    }
}
