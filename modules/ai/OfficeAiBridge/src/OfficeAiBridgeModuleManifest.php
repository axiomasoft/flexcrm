<?php

declare(strict_types=1);

namespace FlexCrm\Modules\OfficeAiBridge;

use FlexCrm\Modules\OfficeAiBridge\Application\Queries\ExecuteOfficeProtocolQuery;
use FlexCrm\Sdk\CellModuleManifest;

/**
 * Declarative `OfficeAiBridge` module manifest for the `ai` cell (1 native MCP tool).
 */
final readonly class OfficeAiBridgeModuleManifest implements CellModuleManifest
{
    public function moduleSlug(): string
    {
        return 'office_ai_bridge';
    }

    public function cellId(): string
    {
        return 'ai';
    }

    public function composerPackage(): string
    {
        return 'flexcrm/mod-office-ai-bridge';
    }

    public function ownedSchemas(): array
    {
        return [];
    }

    public function operationClasses(): array
    {
        return [
            ExecuteOfficeProtocolQuery::class,
        ];
    }

    public function eventConsumers(): array
    {
        return [];
    }

    public function serviceProviderClass(): ?string
    {
        return null;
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

    public function homeApp(): ?string { return $this->cellId(); }
    public function slotContributions(): array { return []; }
    public function adminAssets(): array { return []; }
}
