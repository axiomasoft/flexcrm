<?php

declare(strict_types=1);

namespace FlexCrm\Modules\KnowledgeRag;

use FlexCrm\Modules\KnowledgeRag\Application\Actions\PurgeSubjectKnowledgeAction;
use FlexCrm\Modules\KnowledgeRag\Application\Queries\DiscloseEvidenceQuery;
use FlexCrm\Modules\KnowledgeRag\Application\Queries\SearchCuratedCatalogsQuery;
use FlexCrm\Modules\KnowledgeRag\Application\Queries\SearchKnowledgeChunksQuery;
use FlexCrm\Modules\KnowledgeRag\Infrastructure\KnowledgeRagServiceProvider;
use FlexCrm\Sdk\CellModuleManifest;

/**
 * Declarative `KnowledgeRag` module manifest for the `ai` cell (4 native MCP tools).
 */
final readonly class KnowledgeRagModuleManifest implements CellModuleManifest
{
    public function moduleSlug(): string
    {
        return 'knowledge_rag';
    }

    public function cellId(): string
    {
        return 'ai';
    }

    public function composerPackage(): string
    {
        return 'flexcrm/mod-knowledge-rag';
    }

    public function ownedSchemas(): array
    {
        return ['rag'];
    }

    public function operationClasses(): array
    {
        return [
            SearchKnowledgeChunksQuery::class,
            SearchCuratedCatalogsQuery::class,
            DiscloseEvidenceQuery::class,
            PurgeSubjectKnowledgeAction::class,
        ];
    }

    public function eventConsumers(): array
    {
        return [];
    }

    public function serviceProviderClass(): ?string
    {
        return KnowledgeRagServiceProvider::class;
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
