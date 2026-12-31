<?php

declare(strict_types=1);

namespace FlexCrm\Modules\ExternalEgress;

use FlexCrm\Modules\ExternalEgress\Infrastructure\ExternalEgressServiceProvider;
use FlexCrm\Sdk\CellModuleManifest;

final readonly class ExternalEgressModule implements CellModuleManifest
{
    public function moduleSlug(): string
    {
        return 'external-egress';
    }

    public function cellId(): string
    {
        return 'ai';
    }

    public function composerPackage(): string
    {
        return 'flexcrm/mod-external-egress';
    }

    public function ownedSchemas(): array
    {
        return ['ai_pxm'];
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
        return ExternalEgressServiceProvider::class;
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

    public function rolePresetGrants(): array
    {
        return [];
    }

    public function homeApp(): ?string { return $this->cellId(); }
    public function slotContributions(): array { return []; }
    public function adminAssets(): array { return []; }
}
