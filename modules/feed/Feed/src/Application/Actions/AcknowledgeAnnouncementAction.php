<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Feed\Application\Actions;

use FlexChassis\Kernel\Problem\{DomainProblem, ProblemCategory};
use FlexCrm\Modules\Feed\Application\Dto\{AcknowledgeAnnouncementInput, AcknowledgeAnnouncementOutput};
use Ramsey\Uuid\Uuid;
use FlexCrm\Modules\Feed\Application\Ports\AnnouncementTargets;
use FlexCrm\Modules\Feed\Application\Ports\FeedEntitlements;
use FlexCrm\Modules\Feed\Application\Ports\FeedEvents;
use FlexCrm\Modules\Feed\Application\Ports\FeedTransaction;
use FlexCrm\Modules\Feed\Domain\FeedAccess;
use FlexCrm\Sdk\Attributes\{ExposeMcp, ExposeRest, ExposeWire, HitlPolicy, HttpMethod, IdempotencyPolicy, Operation, RequiresEntitlement, RequiresPermission};
use FlexCrm\Sdk\Operations\OperationContext;

#[Operation(
    id: 'feed.announcements.acknowledge',
    mutation: true,
    idempotency: IdempotencyPolicy::REQUIRED_JCS_24H,
    hitl: HitlPolicy::OPTIONAL_ELICITATION,
    summary: 'Acknowledge reading a mandatory company announcement.',
)]
#[ExposeRest(method: HttpMethod::POST, path: '/api/v1/feed/posts/{postId}/acknowledge')]
#[ExposeWire(path: '/internal/v1/feed/announcements/acknowledge', allowedCallers: ['feed', 'ai'])]
#[ExposeMcp(name: 'feed_announcement_acknowledge', description: 'Acknowledge reading a mandatory company announcement.', idempotentHint: true)]
#[RequiresPermission('feed.post.acknowledge')]
#[RequiresEntitlement(featureKey: 'feed.core.enabled', appSlot: 'plan:base')]
final readonly class AcknowledgeAnnouncementAction
{
    public function __construct(
        private FeedTransaction $transaction,
        private AnnouncementTargets $targets,
        private FeedEvents $events,
        private FeedEntitlements $entitlements,
    ) {}

    #[\NoDiscard]
    public function execute(AcknowledgeAnnouncementInput $input, OperationContext $ctx): AcknowledgeAnnouncementOutput
    {
        if (!Uuid::isValid($input->postId)) {
            throw new DomainProblem(ProblemCategory::Validation, 'feed.invalid_post_id', 'Announcement postId must be a valid UUID.');
        }

        $result = $this->targets->acknowledge($input->postId, $ctx->actorUserId->value);

        return new AcknowledgeAnnouncementOutput($input->postId, $result['acknowledged_at'], $result['newly_acknowledged']);
    }

    /** @return array{acknowledged_at:string,newly_acknowledged:bool} */
    public function handle(FeedAccess $access, string $postId): array
    {
        $access->require('soc.post.acknowledge');
        $this->entitlements->requireFeature($access, 'soc.feed.enabled');
        return $this->transaction->run($access->scope, function () use ($access, $postId): array {
            $result = $this->targets->acknowledge($postId, $access->scope->actorId);
            if ($result['newly_acknowledged']) {
                $this->events->acknowledged($access, $postId, $result['acknowledged_at']);
            }

            return $result;
        });
    }
}
