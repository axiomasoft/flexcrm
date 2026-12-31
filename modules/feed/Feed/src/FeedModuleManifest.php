<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Feed;

use FlexCrm\Modules\Feed\Application\Actions\{
    AcknowledgeAnnouncementAction,
    CreateFeedGroupAction,
    CreateFeedPollAction,
    CreateFeedPostAction,
    EnsureProjectFeedGroupAction,
    ManageFeedGroupMemberAction,
    PublishCompanyAnnouncementAction,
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
    ResolveFeedAccessBatchQuery,
    SearchFeedPostsQuery,
};
use FlexCrm\Modules\Feed\Domain\FeedPermissionCatalogContributor;
use FlexCrm\Modules\Feed\Infrastructure\Outbox\FeedEventConsumer;
use FlexCrm\Modules\Feed\Presentation\Wire\ApplyProjectFenceHandler;
use FlexCMS\Sdk\Events\ConsumerRegistration;
use FlexCMS\Sdk\Placements\AppPlacementDescriptor;
use FlexCMS\Sdk\Placements\PlacementSlot;
use FlexCMS\Sdk\Placements\PlacementSurfaceMode;
use FlexCrm\Sdk\CellModuleManifest;

final readonly class FeedModuleManifest implements CellModuleManifest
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
            PublishCompanyAnnouncementAction::class,
            CreateFeedPollAction::class,
            VoteFeedPollAction::class,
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
        return [
            new AppPlacementDescriptor(
                placementId: 'feed.nav.stream',
                appSlug: 'feed',
                slot: PlacementSlot::LEFT_NAV_PRIMARY,
                surfaceMode: PlacementSurfaceMode::NATIVE_VUE,
                title: 'Лента',
                entrypoint: '/feed/all',
                sortOrder: 25,
            ),
        ];
    }

    public function homeApp(): ?string { return $this->cellId(); }
    public function slotContributions(): array { return []; }
    public function adminAssets(): array { return []; }
}
