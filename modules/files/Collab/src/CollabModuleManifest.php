<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Collab;

use FlexCrm\Modules\Collab\Application\Actions\AddDocumentCommentAction;
use FlexCrm\Modules\Collab\Application\Actions\ApplyDocumentProposalAction;
use FlexCrm\Modules\Collab\Application\Actions\CommitDocumentProposalAction;
use FlexCrm\Modules\Collab\Application\Actions\CreateCollabDocumentAction;
use FlexCrm\Modules\Collab\Application\Actions\ExportSceneAction;
use FlexCrm\Modules\Collab\Application\Actions\ProposeDocumentEditAction;
use FlexCrm\Modules\Collab\Application\Actions\ReadRevisionStateAction;
use FlexCrm\Modules\Collab\Application\Actions\ReadSceneSourceAction;
use FlexCrm\Modules\Collab\Application\Queries\DescribeDocumentQuery;
use FlexCrm\Modules\Collab\Application\Queries\GetDocumentReadSnapshotQuery;
use FlexCrm\Modules\Collab\Application\Queries\GetProposalStatusQuery;
use FlexCrm\Modules\Collab\Application\Queries\ListDocumentCommentsQuery;
use FlexCrm\Modules\Collab\Application\Queries\ReadDocumentExcerptQuery;
use FlexCrm\Modules\Collab\Application\Queries\SearchDocumentContentQuery;
use FlexCrm\Modules\Collab\Infrastructure\Providers\OfficeCollabServiceProvider;
use FlexCrm\Sdk\ModuleManifest;

/**
 * Declarative `Collab` module manifest for the `files` cell (8 MCP tools + Wire/REST operations).
 */
final readonly class CollabModuleManifest implements ModuleManifest
{
    public function moduleSlug(): string
    {
        return 'collab';
    }

    public function cellId(): string
    {
        return 'files';
    }

    public function composerPackage(): string
    {
        return 'flexcrm/mod-collab';
    }

    public function ownedSchemas(): array
    {
        return ['collab'];
    }

    public function operationClasses(): array
    {
        return [
            ReadRevisionStateAction::class,
            SearchDocumentContentQuery::class,
            DescribeDocumentQuery::class,
            ReadDocumentExcerptQuery::class,
            GetProposalStatusQuery::class,
            ListDocumentCommentsQuery::class,
            GetDocumentReadSnapshotQuery::class,
            ProposeDocumentEditAction::class,
            AddDocumentCommentAction::class,
            CommitDocumentProposalAction::class,
            ApplyDocumentProposalAction::class,
            CreateCollabDocumentAction::class,
            ExportSceneAction::class,
            ReadSceneSourceAction::class,
        ];
    }

    public function eventConsumers(): array
    {
        return [];
    }

    public function serviceProviderClass(): ?string
    {
        return OfficeCollabServiceProvider::class;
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
