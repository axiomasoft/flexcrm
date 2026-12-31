<?php

declare(strict_types=1);

namespace FlexCrm\Modules\DocumentTemplates;

use FlexCrm\Modules\DocumentTemplates\Application\Actions\CommitRenderedRevisionAction;
use FlexCrm\Modules\DocumentTemplates\Application\Actions\GrantSigningArtifactDownloadAction;
use FlexCrm\Modules\DocumentTemplates\Application\Actions\RenderTemplateFromEntityAction;
use FlexCrm\Modules\DocumentTemplates\Application\Actions\RenderTemplateToFolderAction;
use FlexCrm\Modules\DocumentTemplates\Application\Actions\SealRenderedRevisionAction;
use FlexCrm\Modules\DocumentTemplates\Application\Queries\DescribeTemplateVariablesQuery;
use FlexCrm\Modules\DocumentTemplates\Application\Queries\ListSigningSafeQuery;
use FlexCrm\Modules\DocumentTemplates\Application\Queries\ListTemplatesQuery;
use FlexCrm\Modules\DocumentTemplates\Application\Queries\ReadSigningArtifactQuery;
use FlexCrm\Modules\DocumentTemplates\Application\Queries\ReadSigningEvidenceQuery;
use FlexCrm\Modules\DocumentTemplates\Infrastructure\Providers\DocumentTemplatesServiceProvider;
use FlexCrm\Sdk\CellModuleManifest;

/**
 * Declarative `DocumentTemplates` module manifest for the `files` cell (3 MCP tools + Wire/REST operations).
 */
final readonly class DocumentTemplatesModuleManifest implements CellModuleManifest
{
    public function moduleSlug(): string
    {
        return 'document_templates';
    }

    public function cellId(): string
    {
        return 'files';
    }

    public function composerPackage(): string
    {
        return 'flexcrm/mod-document-templates';
    }

    public function ownedSchemas(): array
    {
        return ['templates'];
    }

    public function operationClasses(): array
    {
        return [
            ListTemplatesQuery::class,
            DescribeTemplateVariablesQuery::class,
            RenderTemplateFromEntityAction::class,
            CommitRenderedRevisionAction::class,
            RenderTemplateToFolderAction::class,
            SealRenderedRevisionAction::class,
            ListSigningSafeQuery::class,
            ReadSigningArtifactQuery::class,
            ReadSigningEvidenceQuery::class,
            GrantSigningArtifactDownloadAction::class,
        ];
    }

    public function eventConsumers(): array
    {
        return [];
    }

    public function serviceProviderClass(): ?string
    {
        return DocumentTemplatesServiceProvider::class;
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
