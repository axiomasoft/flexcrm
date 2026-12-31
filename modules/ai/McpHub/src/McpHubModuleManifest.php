<?php

declare(strict_types=1);

namespace FlexCrm\Modules\McpHub;

use FlexCrm\Modules\McpHub\Application\Queries\DescribeToolQuery;
use FlexCrm\Modules\McpHub\Application\Queries\DiscoverToolsQuery;
use FlexCrm\Modules\McpHub\Application\Queries\GetConfirmationStatusQuery;
use FlexCrm\Modules\McpHub\Application\Queries\InvokeDelegatedToolQuery;
use FlexCrm\Modules\McpHub\Application\Queries\ListMcpDomainsQuery;
use FlexCrm\Modules\McpHub\Infrastructure\McpHubServiceProvider;
use FlexCrm\Sdk\CellModuleManifest;

/**
 * Declarative `McpHub` module manifest for the `ai` cell (5 native MCP meta-tools;
 * deferred `iFina` federated proxies are excluded from native M15 catalogs per §5.9).
 */
final readonly class McpHubModuleManifest implements CellModuleManifest
{
    public function moduleSlug(): string
    {
        return 'mcp_hub';
    }

    public function cellId(): string
    {
        return 'ai';
    }

    public function composerPackage(): string
    {
        return 'flexcrm/mod-mcp-hub';
    }

    public function ownedSchemas(): array
    {
        return ['mcp_hub'];
    }

    public function operationClasses(): array
    {
        return [
            DiscoverToolsQuery::class,
            DescribeToolQuery::class,
            InvokeDelegatedToolQuery::class,
            ListMcpDomainsQuery::class,
            GetConfirmationStatusQuery::class,
        ];
    }

    public function eventConsumers(): array
    {
        return [];
    }

    public function serviceProviderClass(): ?string
    {
        return McpHubServiceProvider::class;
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
