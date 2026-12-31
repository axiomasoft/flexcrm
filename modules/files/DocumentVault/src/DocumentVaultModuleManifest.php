<?php

declare(strict_types=1);

namespace FlexCrm\Modules\DocumentVault;

use FlexCrm\Modules\DocumentVault\Infrastructure\Consumers\InitialFilesDirectoryConsumer;
use FlexCMS\Sdk\Events\ConsumerRegistration;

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
use FlexCrm\Sdk\CellModuleManifest;
use FlexCMS\Sdk\Access\PermissionCatalogContributor;
use FlexCMS\Sdk\Access\PermissionDefinition;
use FlexCMS\Sdk\Access\RolePresetGrant;
use FlexCMS\Sdk\Placements\AppPlacementDescriptor;
use FlexCMS\Sdk\Placements\PlacementSlot;
use FlexCMS\Sdk\Placements\PlacementSurfaceMode;
use FlexCrm\Modules\DocumentVault\Application\Actions\ReadDrivePageAction;
use FlexCrm\Modules\DocumentVault\Application\Actions\SelectRevisionAction;
use FlexCrm\Modules\DocumentVault\Application\Actions\RecordNodeViewAction;
use FlexCrm\Modules\DocumentVault\Application\Actions\ReadNodeInspectorAction;
use FlexCrm\Modules\DocumentVault\Application\Actions\PreviewDriveMoveAction;
use FlexCrm\Modules\DocumentVault\Application\Actions\ConfirmDriveMoveAction;
use FlexCrm\Modules\DocumentVault\Application\Actions\CreateSceneAction;
use FlexCrm\Modules\DocumentVault\Application\Queries\ListRecentNodesQuery;
use FlexCrm\Modules\DocumentVault\Application\Queries\ReadSceneQuery;
use FlexCrm\Modules\DocumentVault\Presentation\Wire\GrantSiteReleaseMediaWireHandler;

/**
 * Declarative `DocumentVault` module manifest for the `files` cell (10 MCP tools + Wire/REST operations).
 */
final readonly class DocumentVaultModuleManifest implements CellModuleManifest, PermissionCatalogContributor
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
            ReadDrivePageAction::class,
            SelectRevisionAction::class,
            CreateSceneAction::class,
            ReadSceneQuery::class,
            ListRecentNodesQuery::class,
            RecordNodeViewAction::class,
            ReadNodeInspectorAction::class,
            PreviewDriveMoveAction::class,
            ConfirmDriveMoveAction::class,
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
            GrantSiteReleaseMediaWireHandler::class,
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
        return [self::class];
    }

    public function permissions(): array
    {
        return [
            new PermissionDefinition(
                key: 'files.objects.read', domain: 'files', title: 'Read visible drive objects',
                description: 'Read authorized drives and nodes, and maintain personal recent and starred records.',
                supportedScopes: ['company'],
            ),
            new PermissionDefinition(
                key: 'files.objects.write', domain: 'files', title: 'Modify visible drive objects',
                description: 'Modify drive objects, revisions and access within explicitly granted fields and current node permissions.',
                supportedScopes: ['company'], sensitive: true,
            ),
        ];
    }

    public function rolePresetGrants(): array
    {
        return [new RolePresetGrant('system_account_owner', ['files.objects.read', 'files.objects.write'])];
    }

    private static function driveFields(): array
    {
        return [
            'id', 'name', 'profile', 'status', 'drive_id', 'parent_id', 'kind', 'mime', 'extension', 'size_bytes', 'sequence', 'etag',
            'inherits_access', 'properties', 'created_at', 'created_by', 'updated_at', 'updated_by',
            'content_modified_at', 'content_modified_by', 'trashed_at', 'trashed_by', 'trash_root',
            'presentation', 'presentation.handler', 'presentation.document_type', 'presentation.type_available',
            'presentation.viewer', 'presentation.viewer.key', 'presentation.viewer.props', 'presentation.capabilities',
            'abilities', 'viewer', 'viewer.starred', 'openedAt', 'scan_status', 'file', 'file.revision_id', 'file.revision_number',
            'file.size_bytes', 'file.sha256', 'file.mime', 'file.scan_status', 'document', 'document.type',
            'document.schema_version', 'document.state_version', 'document.collab_epoch', 'document.revision_id', 'sync_key',
            'capabilities', 'sections', 'sections.properties', 'sections.properties.inherits',
            'sections.properties.createdAt', 'sections.access', 'sections.access.kind', 'sections.access.role',
            'sections.access.expiresAt', 'sections.activity', 'sections.activity.items',
            'sections.activity.items.id', 'sections.activity.items.verb', 'sections.activity.items.createdAt',
            'sections.activity.nextCursor', 'sections.preview', 'sections.preview.available', 'sections.grants',
            'sections.grants.available', 'sections.shares', 'sections.shares.available', 'move', 'move.conflicts',
            'move.aclChanges', 'move.aclChanges.inherits', 'move.aclChanges.directRetained',
            'move.aclChanges.inheritedLost', 'move.aclChanges.inheritedGained', 'move.aclChanges.expandedSubjects',
            'move.sourceEtag', 'move.targetEtag', 'move.confirmation', 'revisions', 'revisions.id',
            'revisions.number', 'revisions.size_bytes', 'revisions.mime', 'revisions.declared_mime',
            'revisions.sha256', 'revisions.scan_status', 'revisions.keep_forever', 'revisions.is_head',
            'revisions.created_by', 'revisions.created_at', 'grants', 'grants.id', 'grants.node_id',
            'grants.subject', 'grants.subject.type', 'grants.subject.id', 'grants.role', 'grants.role_version',
            'grants.scope', 'grants.expires_at', 'grants.created_by', 'grants.created_at', 'shares', 'shares.id',
            'shares.node_id', 'shares.role', 'shares.role_version', 'shares.audience', 'shares.scope',
            'shares.expires_at', 'shares.max_uses', 'shares.use_count', 'shares.has_password',
            'shares.token_generation', 'shares.version', 'shares.etag', 'shares.created_by', 'shares.created_at',
            'nodeId', 'type', 'mode', 'version',
            'head', 'head.revisionId', 'head.version', 'head.checkpointVersion',
            'pin', 'pin.revisionId', 'pin.version', 'document.content',
            'document.revisions', 'document.revisions.id', 'document.revisions.number', 'document.revisions.schema_version',
            'document.revisions.collab_protocol', 'document.revisions.collab_state_format', 'document.revisions.type', 'document.revisions.collab_epoch',
            'document.revisions.label', 'document.revisions.is_autosave', 'document.revisions.keep_forever', 'document.revisions.content_hash',
            'document.revisions.is_head', 'document.revisions.created_by', 'document.revisions.created_at', 'document.comment',
            'document.comment.id', 'document.comment.node_id', 'document.comment.parent_id', 'document.comment.actor_id',
            'document.comment.body', 'document.comment.version', 'document.comment.created_at', 'document.comment.edited_at',
            'document.comment.resolved_at', 'document.comment.archived_at', 'document.comment.anchor', 'document.comment.anchor.id',
            'document.comment.anchor.generation', 'document.comment.anchor.source_position', 'document.comment.anchor.schema_version', 'document.comment.anchor.block_id',
            'document.comment.anchor.selector_kind', 'document.comment.anchor.selector_payload', 'document.comment.anchor.quote_text', 'document.comment.anchor.state',
            'document.comment.anchor.version', 'document.pin', 'document.pin.revision_id', 'document.pin.reason',
            'document.pin.source_generation', 'document.pin.source_position', 'document.pin.pinned_at', 'document.pin.expires_at',
            'document.docx', 'document.docx.id', 'document.docx.kind', 'document.docx.state',
            'document.docx.source_generation', 'document.docx.source_position', 'document.docx.error_code', 'sheet',
            'sheet.marker', 'sheet.marker.generation', 'sheet.marker.position', 'sheet.marker.sha256',
            'sheet.ranges', 'sheet.pv', 'sheet.pv.global', 'sheet.pv.drive',
            'sheet.pv.node', 'sheet.pv.subject',
        ];
    }

    private static function driveWriteFields(): array
    {
        return [...self::driveFields(), 'restore', 'restore.on_conflict', 'revisions.file', 'document.comment.resolved', 'document.docx.file', 'sheet.commands'];
    }

    public function permissionMetadata(): array
    {
        return [
            'files.objects.read' => ['fls_fields' => self::driveFields()],
            'files.objects.write' => ['fls_fields' => self::driveWriteFields()],
        ];
    }

    public function presetMetadata(): array
    {
        $fields = array_fill_keys(self::driveFields(), ['mode' => 'read_only']);
        $patterns = array_map(static fn (string $glob): array => ['glob' => $glob, 'mode' => 'read_only'], [
            'properties.*', 'presentation.viewer.props.*', 'presentation.capabilities.*', 'abilities.*',
        ]);
        $read = ['default_mode' => 'hidden', 'fields' => $fields, 'patterns' => $patterns];
        $write = $read;
        $write['fields'] = array_fill_keys(self::driveWriteFields(), ['mode' => 'read_only']);
        foreach ([
            'name', 'parent_id', 'trashed_at', 'restore.on_conflict', 'revisions.file', 'file.revision_id', 'revisions.keep_forever',
            'grants.subject.type', 'grants.subject.id', 'grants.role', 'grants.scope', 'grants.expires_at',
            'grants.id', 'shares.role', 'shares.audience', 'shares.scope', 'shares.expires_at', 'shares.id',
            'document.type', 'document.content', 'document.pin.revision_id', 'document.comment.body',
            'document.comment.anchor', 'document.comment.resolved', 'document.docx.file', 'sheet.commands',
        ] as $field) {
            $write['fields'][$field] = ['mode' => 'read_write'];
        }

        return ['system_account_owner' => ['grants' => [
            'files.objects.read' => ['data_scope' => 'company', 'field_policy' => $read],
            'files.objects.write' => ['data_scope' => 'company', 'field_policy' => $write],
        ]]];
    }

    public function settingsContributors(): array
    {
        return [];
    }

    public function placements(): array
    {
        return [
            new AppPlacementDescriptor(
                placementId: 'files.nav.drive',
                appSlug: 'files',
                slot: PlacementSlot::LEFT_NAV_PRIMARY,
                surfaceMode: PlacementSurfaceMode::NATIVE_VUE,
                title: 'Диск',
                entrypoint: '/drive/files',
                sortOrder: 30,
            ),
        ];
    }

    public function homeApp(): ?string { return $this->cellId(); }
    public function slotContributions(): array { return []; }
    public function adminAssets(): array { return []; }
}
