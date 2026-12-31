<?php

declare(strict_types=1);

namespace FlexCrm\Modules\AgentRuntime;

use FlexCrm\Modules\AgentRuntime\Application\Actions\CancelAgentRunAction;
use FlexCrm\Modules\AgentRuntime\Application\Queries\GetAgentRunStatusQuery;
use FlexCrm\Modules\AgentRuntime\Infrastructure\AgentRuntimeServiceProvider;
use FlexCMS\Sdk\Placements\AppPlacementDescriptor;
use FlexCMS\Sdk\Placements\PlacementSlot;
use FlexCMS\Sdk\Placements\PlacementSurfaceMode;
use FlexCrm\Sdk\CellModuleManifest;

/**
 * Declarative `AgentRuntime` module manifest for the `ai` cell (2 native MCP tools).
 */
final readonly class AgentRuntimeModuleManifest implements CellModuleManifest
{
    public function moduleSlug(): string
    {
        return 'agent_runtime';
    }

    public function cellId(): string
    {
        return 'ai';
    }

    public function composerPackage(): string
    {
        return 'flexcrm/mod-agent-runtime';
    }

    public function ownedSchemas(): array
    {
        return ['ai'];
    }

    public function operationClasses(): array
    {
        return [
            GetAgentRunStatusQuery::class,
            CancelAgentRunAction::class,
        ];
    }

    public function eventConsumers(): array
    {
        return [];
    }

    public function serviceProviderClass(): ?string
    {
        return AgentRuntimeServiceProvider::class;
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
        return [
            new AppPlacementDescriptor(
                placementId: 'ai.nav.assistant',
                appSlug: 'ai',
                slot: PlacementSlot::LEFT_NAV_APPS,
                surfaceMode: PlacementSurfaceMode::NATIVE_VUE,
                title: 'AI Ассистент',
                entrypoint: '/ai/assistant',
                sortOrder: 80,
            ),
        ];
    }

    public function homeApp(): ?string { return $this->cellId(); }
    public function slotContributions(): array { return []; }
    public function adminAssets(): array { return []; }
}
