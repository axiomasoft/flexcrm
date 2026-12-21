<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Feed;

use FlexCrm\Modules\Feed\Application\Actions\{
    AcknowledgeAnnouncementAction,
    ClosePollAction,
    CreateFeedGroupAction,
    CreateFeedPollAction,
    CreateFeedPostAction,
    EnsureProjectFeedGroupAction,
    ManageFeedGroupMemberAction,
    PreviewPostAudienceAction,
    PublishCompanyAnnouncementAction,
    ReadPostOutcomeAction,
    ResolvePostSubjectsAction,
    VoteFeedPollAction,
};
use FlexCrm\Modules\Feed\Application\Queries\{
    CheckFeedExistBatchQuery,
    GetAnnouncementAckReportQuery,
    GetFeedPollResultsQuery,
    GetFeedPostQuery,
    GetFeedSummaryBatchQuery,
    ListFeedGroupsQuery,
    ListFeedPostsQuery,
    ReadPostPublishStatusQuery,
    ResolveFeedAccessBatchQuery,
    SearchFeedPostsQuery,
};
use FlexCrm\Modules\Feed\Domain\FeedPermissionCatalogContributor;
use FlexCrm\Modules\Feed\Infrastructure\Outbox\FeedEventConsumer;
use FlexCrm\Modules\Feed\Presentation\Wire\ApplyProjectFenceHandler;
use FlexCrm\Sdk\Events\ConsumerRegistration;
use FlexCrm\Sdk\ModuleManifest;

final readonly class FeedModuleManifest implements ModuleManifest
{
    public const array PROJECT_WIRE_ROUTES = [
        EnsureProjectFeedGroupAction::PATH => EnsureProjectFeedGroupAction::OPERATION,
        ApplyProjectFenceHandler::PATH => ApplyProjectFenceHandler::OPERATION,
    ];

    public function moduleSlug(): string
    {
        return 'feed';
    }

    public function cellId(): string
    {
        return 'feed';
    }

    public function composerPackage(): string
    {
        return 'flexcrm/mod-feed';
    }

    public function ownedSchemas(): array
    {
        return ['feed'];
    }

    public function operationClasses(): array
    {
        return [
            ListFeedPostsQuery::class,
            GetFeedPostQuery::class,
            SearchFeedPostsQuery::class,
            ListFeedGroupsQuery::class,
            GetAnnouncementAckReportQuery::class,
            GetFeedPollResultsQuery::class,
            AcknowledgeAnnouncementAction::class,
            CreateFeedPostAction::class,
            PreviewPostAudienceAction::class,
            ReadPostPublishStatusQuery::class,
            ResolvePostSubjectsAction::class,
            PublishCompanyAnnouncementAction::class,
            CreateFeedPollAction::class,
            VoteFeedPollAction::class,
            ClosePollAction::class,
            ReadPostOutcomeAction::class,
            CreateFeedGroupAction::class,
            EnsureProjectFeedGroupAction::class,
            ManageFeedGroupMemberAction::class,
            ResolveFeedAccessBatchQuery::class,
            GetFeedSummaryBatchQuery::class,
            CheckFeedExistBatchQuery::class,
        ];
    }

    public function eventConsumers(): array
    {
        return [
            new ConsumerRegistration('feed.activity_projector', 'crm.deal.created.v1', FeedEventConsumer::class, 50, true),
            new ConsumerRegistration('feed.membership_projector', 'org.user.deactivated.v1', FeedEventConsumer::class, 50, true),
        ];
    }

    public function serviceProviderClass(): ?string
    {
        return CompanyFeedServiceProvider::class;
    }

    public function entityTypeContributors(): array
    {
        return [];
    }

    public function permissionCatalogContributors(): array
    {
        return [FeedPermissionCatalogContributor::class];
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
