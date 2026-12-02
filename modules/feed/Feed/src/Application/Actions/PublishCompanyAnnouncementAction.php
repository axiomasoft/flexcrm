<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Feed\Application\Actions;

use FlexChassis\Kernel\Problem\{DomainProblem, ProblemCategory};
use FlexCrm\Modules\Feed\Application\Dto\{PublishCompanyAnnouncementInput, PublishCompanyAnnouncementOutput};
use FlexCrm\Modules\Feed\Application\Ports\{AnnouncementTargets, FeedIdGenerator};
use FlexCrm\Modules\Feed\Application\Support\FeedOperationScope;
use FlexCrm\Modules\Feed\Contracts\FeedPost;
use FlexCrm\Sdk\Attributes\{ExposeMcp, ExposeRest, ExposeWire, HitlPolicy, HttpMethod, IdempotencyPolicy, Operation, RequiresEntitlement, RequiresPermission};
use FlexCrm\Sdk\Operations\OperationContext;

#[Operation(
    id: 'feed.announcements.publish_company',
    mutation: true,
    idempotency: IdempotencyPolicy::REQUIRED_JCS_24H,
    hitl: HitlPolicy::REQUIRED_CONFIRMATION_GATE,
    summary: 'Publish a mandatory or broadcast company announcement.',
)]
#[ExposeRest(method: HttpMethod::POST, path: '/api/v1/feed/announcements', successStatus: 201)]
#[ExposeWire(path: '/internal/v1/feed/announcements/publish-company', allowedCallers: ['feed', 'ai'])]
#[ExposeMcp(name: 'feed_announcement_publish', description: 'Publish a company-wide announcement requiring confirmation.')]
#[RequiresPermission('feed.post.publish_company')]
#[RequiresEntitlement(featureKey: 'feed.core.enabled', appSlot: 'plan:base')]
final readonly class PublishCompanyAnnouncementAction
{
    public function __construct(
        private ?AnnouncementTargets $targets = null,
        private ?FeedIdGenerator $ids = null,
        private ?PublishFeedPostAction $publisher = null,
    ) {}

    #[\NoDiscard]
    public function execute(PublishCompanyAnnouncementInput $input, OperationContext $ctx): PublishCompanyAnnouncementOutput
    {
        $body = trim($input->body);
        if ($body === '') {
            throw new DomainProblem(ProblemCategory::Validation, 'feed.invalid_announcement_body', 'Announcement body must not be empty.');
        }
        if ($this->targets === null || $this->ids === null) {
            throw new DomainProblem(ProblemCategory::Unavailable, 'feed.targets_unavailable', 'Announcement targets port is unavailable.');
        }

        $access = FeedOperationScope::access($ctx, ['soc.post.publish_company']);
        $postId = $this->ids->nextId();
        $post = new FeedPost(
            $postId,
            'announcement',
            mb_substr($body, 0, 120),
            $body,
            'company.feed',
            (string) $access->companyId(),
            null,
            $input->requiresAck,
        );

        if ($this->publisher !== null) {
            $this->publisher->handle($access, $post);
            $report = $this->targets->report($postId, null);
            $enrolledCount = (int) ($report['total_targets'] ?? count($input->targetUserIds));
        } else {
            $enrolledCount = count($input->targetUserIds);
        }

        return new PublishCompanyAnnouncementOutput($postId, $enrolledCount, gmdate(DATE_ATOM));
    }
}
