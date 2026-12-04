<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Billing;

use FlexCrm\Modules\Billing\Infrastructure\SaasBillingServiceProvider;
use FlexCrm\Sdk\ModuleManifest;

/**
 * Declarative `Billing` module manifest for the Control Plane cell (`ADR-N02`, `ADR-N08`, `ADR-N22`, `ADR-N24`).
 */
final readonly class BillingModuleManifest implements ModuleManifest
{
    public function moduleSlug(): string
    {
        return 'billing';
    }

    public function cellId(): string
    {
        return 'central';
    }

    public function composerPackage(): string
    {
        return 'flexcrm/mod-billing';
    }

    public function ownedSchemas(): array
    {
        return ['billing'];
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
        return SaasBillingServiceProvider::class;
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
}
