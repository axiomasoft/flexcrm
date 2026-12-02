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
use FlexCrm\Modules\Messenger\Domain\MessengerPermissionCatalogContributor;
use FlexCrm\Sdk\ModuleManifest;

final readonly class MessengerModuleManifest implements ModuleManifest
{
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

    public function eventConsumers(): array
    {
        return [];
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
        return [];
    }
}
