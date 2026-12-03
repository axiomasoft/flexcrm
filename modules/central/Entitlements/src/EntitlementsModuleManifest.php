<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Entitlements;

use FlexCrm\Modules\Entitlements\Infrastructure\Catalog\EntitlementsPermissionContributor;
use FlexCrm\Modules\Entitlements\Infrastructure\EntitlementsServiceProvider;
use FlexCrm\Sdk\ModuleManifest;

/**
 * Declarative `Entitlements` module manifest (`ADR-N02`, `ADR-N17`).
 */
final readonly class EntitlementsModuleManifest implements ModuleManifest
{
    public function moduleSlug(): string
    {
        return 'entitlements';
    }

    public function cellId(): string
    {
        return 'central';
    }

    public function composerPackage(): string
    {
        return 'flexcrm/mod-entitlements';
    }

    public function ownedSchemas(): array
    {
        return ['entitlements'];
    }

    public function operationClasses(): array
    {
        return [];
    }

    public function eventConsumers(): array
    {
        return [];
    }

    public function serviceProviderClass(): ?string
    {
        return EntitlementsServiceProvider::class;
    }

    public function entityTypeContributors(): array
    {
        return [];
    }

    public function permissionCatalogContributors(): array
    {
        return [
            EntitlementsPermissionContributor::class,
        ];
    }

    public function settingsContributors(): array
    {
        return [];
    }

    public function placements(): array
    {
        return [];
    }
}
