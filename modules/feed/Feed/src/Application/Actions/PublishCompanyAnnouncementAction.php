<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Feed\Application\Actions;

use FlexChassis\Kernel\Problem\{DomainProblem, ProblemCategory};
use FlexCrm\Modules\Feed\Application\Dto\{PublishCompanyAnnouncementInput, PublishCompanyAnnouncementOutput};
use FlexCrm\Modules\Feed\Application\Ports\{AnnouncementTargets, FeedIdGenerator};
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
#[ExposeMcp(name: 'feed_publish_company_announcement', description: 'Publish a company-wide announcement requiring confirmation.')]
#[RequiresPermission('feed.post.publish_company')]
#[RequiresEntitlement(featureKey: 'feed.core.enabled', appSlot: 'plan:base')]
final readonly class PublishCompanyAnnouncementAction
{
    public function __construct(
        private ?AnnouncementTargets $targets = null,
        private ?FeedIdGenerator $ids = null,
    ) {}

    #[\NoDiscard]
    public function execute(PublishCompanyAnnouncementInput $input, OperationContext $ctx): PublishCompanyAnnouncementOutput
    {
        if (trim($input->body) === '') {
            throw new DomainProblem(ProblemCategory::Validation, 'feed.invalid_announcement_body', 'Announcement body must not be empty.');
        }
        if ($this->targets === null || $this->ids === null) {
            throw new DomainProblem(ProblemCategory::Unavailable, 'feed.targets_unavailable', 'Announcement targets port is unavailable.');
        }

        return new PublishCompanyAnnouncementOutput($this->ids->nextId(), count($input->targetUserIds), gmdate(DATE_ATOM));
    }
}
