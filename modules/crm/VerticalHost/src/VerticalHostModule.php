<?php

declare(strict_types=1);

namespace FlexCrm\Modules\VerticalHost;

use FlexCrm\Modules\VerticalHost\Application\Actions\DisableAppAction;
use FlexCrm\Modules\VerticalHost\Application\Actions\InstallAppAction;
use FlexCrm\Modules\VerticalHost\Application\Actions\StartOffboardExportAction;
use FlexCrm\Modules\VerticalHost\Application\Actions\UpgradeAppAction;
use FlexCrm\Modules\VerticalHost\Application\Queries\ListInstalledAppsQuery;
use FlexCrm\Modules\VerticalHost\Application\Queries\ResolvePlacementsQuery;
use FlexCrm\Modules\VerticalHost\Infrastructure\Security\VerticalHostPermissionCatalog;
use FlexCrm\Modules\VerticalHost\Infrastructure\VerticalHostServiceProvider;
use FlexCrm\Sdk\ModuleManifest;

final readonly class VerticalHostModule implements ModuleManifest
{
    public function moduleSlug(): string
    {
        return 'vertical-host';
    }

    public function cellId(): string
    {
        return 'crm';
    }

    public function composerPackage(): string
    {
        return 'flexcrm/mod-vertical-host';
    }

    public function ownedSchemas(): array
    {
        return ['mod'];
    }

    public function operationClasses(): array
    {
        return [
            InstallAppAction::class,
            UpgradeAppAction::class,
            DisableAppAction::class,
            StartOffboardExportAction::class,
            ListInstalledAppsQuery::class,
            ResolvePlacementsQuery::class,
        ];
    }

    public function eventConsumers(): array
    {
        return [];
    }

    public function serviceProviderClass(): ?string
    {
        return VerticalHostServiceProvider::class;
    }

    public function entityTypeContributors(): array
    {
        return [];
    }

    public function permissionCatalogContributors(): array
    {
        return [VerticalHostPermissionCatalog::class];
    }

    public function settingsContributors(): array
    {
        return [];
    }

    public function placements(): array
    {
        return [];
    }

    public function rolePresetGrants(): array
    {
        return [];
    }
}
