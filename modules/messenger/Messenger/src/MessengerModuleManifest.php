<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Messenger;

use FlexCrm\Modules\Messenger\Application\Actions\{
    AppendStructuredBlocksAction,
    BindChatAttachmentAction,
    CreateChatPollAction,
    EnsureProjectSpaceAction,
    MarkChannelReadAction,
    PostInternalMessageAction,
    PostWhisperNoteAction,
    PurgeMessengerSubjectAction,
    SendExternalOmnichannelReplyAction,
    ToggleMessageReactionAction,
};
use FlexCrm\Modules\Messenger\Application\Queries\{
    EnsureOrGetDiscussionQuery,
    GetMessengerErasureStatusQuery,
    GetThreadRepliesQuery,
    GetUnreadSummaryQuery,
    ListChannelMessagesQuery,
    ListChannelsQuery,
    ListOmnichannelChannelsQuery,
    SearchMessagesQuery,
};
use FlexCrm\Modules\Messenger\Application\Services\EntityDiscussionSyncService;
use FlexCrm\Modules\Messenger\Domain\MessengerPermissionCatalogContributor;
use FlexCrm\Modules\Messenger\Presentation\Wire\ApplyProjectFenceHandler;
use FlexCMS\Sdk\Events\ConsumerRegistration;
use FlexCMS\Sdk\Placements\AppPlacementDescriptor;
use FlexCMS\Sdk\Placements\PlacementSlot;
use FlexCMS\Sdk\Placements\PlacementSurfaceMode;
use FlexCrm\Sdk\CellModuleManifest;

final readonly class MessengerModuleManifest implements CellModuleManifest
{
    // These REST operations run through the MessengerAccess admission and owner transactions.
    public const string ENTITY_ATTACHMENT_BIND = 'comms.entity_discussions.attachments.bind';
    public const string ENTITY_ATTACHMENT_READ = 'comms.entity_discussions.attachments.read';
    public const string READ_MESSAGE_REFERENCE_PATH = '/internal/v1/messenger/read-message-reference';
    public const string READ_MESSAGE_REFERENCE_OPERATION = 'messenger.channels.read_message_reference';
    public const string DISCUSSION_RESOLVE_OPERATION = 'messenger.discussions.resolve';
    public const string DISCUSSION_STATUS_OPERATION = 'messenger.discussions.resolve_status';
    public const string DISCUSSION_SEND_OUTCOME_OPERATION = 'discussions.messages.lookup_send';
    public const string CHANNEL_SEND_OUTCOME_OPERATION = 'comms.messages.lookup_send';

    public const array PROJECT_WIRE_ROUTES = [
        EnsureProjectSpaceAction::PATH => EnsureProjectSpaceAction::OPERATION,
        ApplyProjectFenceHandler::PATH => ApplyProjectFenceHandler::OPERATION,
    ];

    public function moduleSlug(): string
    {
        return 'messenger';
    }

    public function cellId(): string
    {
        return 'messenger';
    }

    public function composerPackage(): string
    {
        return 'flexcrm/mod-messenger';
    }

    public function ownedSchemas(): array
    {
        return ['messenger'];
    }

    public function operationClasses(): array
    {
        return [
            EnsureOrGetDiscussionQuery::class,
            ListChannelsQuery::class,
            ListChannelMessagesQuery::class,
            GetThreadRepliesQuery::class,
            SearchMessagesQuery::class,
            GetUnreadSummaryQuery::class,
            ListOmnichannelChannelsQuery::class,
            GetMessengerErasureStatusQuery::class,
            PostInternalMessageAction::class,
            PostWhisperNoteAction::class,
            ToggleMessageReactionAction::class,
            MarkChannelReadAction::class,
            CreateChatPollAction::class,
            BindChatAttachmentAction::class,
            SendExternalOmnichannelReplyAction::class,
            AppendStructuredBlocksAction::class,
            EnsureProjectSpaceAction::class,
            PurgeMessengerSubjectAction::class,
        ];
    }

    /**
     * Entity lifecycle consumers of the crm EntityDirectory outbox (ADR-N28, CF-15): ACL changes drive the 4-state
     * discussion binding machine and merges switch source channels to `read_only_merged`.
     */
    public function eventConsumers(): array
    {
        return [
            new ConsumerRegistration('messenger.entity_acl_sync', EntityDiscussionSyncService::EVENT_ACL_CHANGED, EntityDiscussionSyncService::class, 50, true),
            new ConsumerRegistration('messenger.entity_merge_sync', EntityDiscussionSyncService::EVENT_MERGED, EntityDiscussionSyncService::class, 50, true),
        ];
    }

    public function serviceProviderClass(): ?string
    {
        return MessengerServiceProvider::class;
    }

    public function entityTypeContributors(): array
    {
        return [];
    }

    public function permissionCatalogContributors(): array
    {
        return [MessengerPermissionCatalogContributor::class];
    }

    public function settingsContributors(): array
    {
        return [];
    }

    public function placements(): array
    {
        return [
            new AppPlacementDescriptor(
                placementId: 'messenger.nav.chats',
                appSlug: 'messenger',
                slot: PlacementSlot::LEFT_NAV_PRIMARY,
                surfaceMode: PlacementSurfaceMode::NATIVE_VUE,
                title: 'Мессенджер',
                entrypoint: '/messenger/chats',
                sortOrder: 20,
            ),
        ];
    }

    public function homeApp(): ?string { return $this->cellId(); }
    public function slotContributions(): array { return []; }
    public function adminAssets(): array { return []; }
}
