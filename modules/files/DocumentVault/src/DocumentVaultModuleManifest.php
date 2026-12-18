<?php

declare(strict_types=1);

namespace FlexCrm\Modules\DocumentVault;

use FlexCrm\Modules\DocumentVault\Infrastructure\Consumers\InitialFilesDirectoryConsumer;
use FlexCrm\Sdk\Events\ConsumerRegistration;

use FlexCrm\Modules\DocumentVault\Application\Actions\BindBlobPointerAction;
use FlexCrm\Modules\DocumentVault\Application\Actions\CopyNodeToEntityDriveAction;
use FlexCrm\Modules\DocumentVault\Application\Actions\CreateFolderAction;
use FlexCrm\Modules\DocumentVault\Application\Actions\CreateUploadSessionAction;
use FlexCrm\Modules\DocumentVault\Application\Actions\DetachNodePointersAction;
use FlexCrm\Modules\DocumentVault\Application\Actions\EnsureEntityDriveAction;
use FlexCrm\Modules\DocumentVault\Application\Actions\MoveNodeAction;
use FlexCrm\Modules\DocumentVault\Application\Actions\PlaceLegalHoldAction;
use FlexCrm\Modules\DocumentVault\Application\Actions\PromotePersonalNodeAction;
use FlexCrm\Modules\DocumentVault\Application\Actions\ReleaseLegalHoldAction;
use FlexCrm\Modules\DocumentVault\Application\Actions\RequestNodesErasureAction;
use FlexCrm\Modules\DocumentVault\Application\Actions\UpdateNodeGrantAction;
use FlexCrm\Modules\DocumentVault\Application\Queries\CheckFilesExistBatchQuery;
use FlexCrm\Modules\DocumentVault\Application\Queries\EvaluateFilesAclBatchQuery;
use FlexCrm\Modules\DocumentVault\Application\Queries\GetFilesSummaryBatchQuery;
use FlexCrm\Modules\DocumentVault\Application\Queries\GetNodeMetaBatchQuery;
use FlexCrm\Modules\DocumentVault\Application\Queries\GetNodeMetaQuery;
use FlexCrm\Modules\DocumentVault\Application\Queries\ListFolderQuery;
use FlexCrm\Modules\DocumentVault\Application\Queries\ResolveFilesAccessBatchQuery;
use FlexCrm\Modules\DocumentVault\Application\Queries\SearchNodesQuery;
use FlexCrm\Modules\DocumentVault\Infrastructure\Providers\DocumentVaultServiceProvider;
use FlexCrm\Sdk\ModuleManifest;

/**
 * Declarative `DocumentVault` module manifest for the `files` cell (10 MCP tools + Wire/REST operations).
 */
final readonly class DocumentVaultModuleManifest implements ModuleManifest
{
    public function moduleSlug(): string
    {
        return 'document_vault';
    }

    public function cellId(): string
    {
        return 'files';
    }

    public function composerPackage(): string
    {
        return 'flexcrm/mod-document-vault';
    }

    public function ownedSchemas(): array
    {
        return ['vault'];
    }

    public function operationClasses(): array
    {
        return [
            SearchNodesQuery::class,
            ListFolderQuery::class,
            GetNodeMetaQuery::class,
            GetNodeMetaBatchQuery::class,
            CheckFilesExistBatchQuery::class,
            EvaluateFilesAclBatchQuery::class,
            GetFilesSummaryBatchQuery::class,
            ResolveFilesAccessBatchQuery::class,
            EnsureEntityDriveAction::class,
            CreateFolderAction::class,
            PromotePersonalNodeAction::class,
            MoveNodeAction::class,
            UpdateNodeGrantAction::class,
            PlaceLegalHoldAction::class,
            ReleaseLegalHoldAction::class,
            BindBlobPointerAction::class,
            CopyNodeToEntityDriveAction::class,
            CreateUploadSessionAction::class,
            DetachNodePointersAction::class,
            RequestNodesErasureAction::class,
        ];
    }

    public function eventConsumers(): array
    {
        return [new ConsumerRegistration(InitialFilesDirectoryConsumer::NAME, InitialFilesDirectoryConsumer::EVENT, InitialFilesDirectoryConsumer::class, 20)];
    }

    public function serviceProviderClass(): ?string
    {
        return DocumentVaultServiceProvider::class;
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
