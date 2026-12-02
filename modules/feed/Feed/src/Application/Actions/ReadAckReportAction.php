<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Feed\Application\Actions;

use FlexChassis\Kernel\Problem\{DomainProblem, ProblemCategory};
use FlexCrm\Modules\Feed\Application\Ports\AnnouncementTargets;
use FlexCrm\Modules\Feed\Application\Ports\FeedEntitlements;
use FlexCrm\Modules\Feed\Application\Ports\FeedTransaction;
use FlexCrm\Modules\Feed\Contracts\FeedUuid;
use FlexCrm\Modules\Feed\Domain\FeedAccess;

final readonly class ReadAckReportAction
{
    public function __construct(
        private FeedTransaction $transaction,
        private AnnouncementTargets $targets,
        private FeedEntitlements $entitlements,
    ) {}

    /** @return array{post_id:string,total_targets:int,acknowledged_count:int,pending_count:int,exempt_count:int,pending_users:list<array<string,mixed>>,next_cursor:?string} */
    public function handle(FeedAccess $access, string $postId, ?string $afterUserId, int $limit): array
    {
        $this->entitlements->requireFeature($access, 'soc.feed.enabled');
        if (!FeedUuid::isValid($postId) || ($afterUserId !== null && !FeedUuid::isValid($afterUserId))) {
            throw new DomainProblem(ProblemCategory::Validation, 'feed.invalid_ack_report_cursor', 'Invalid acknowledgement report cursor.');
        }
        $limit = min(max($limit, 1), 100);
        $canPublishCompany = in_array('soc.post.publish_company', $access->capabilities, true);

        return $this->transaction->run($access->scope, fn (): array => $this->targets->ackReport(
            $postId,
            $access->actorId(),
            $canPublishCompany,
            $afterUserId,
            $limit,
        ));
    }
}
