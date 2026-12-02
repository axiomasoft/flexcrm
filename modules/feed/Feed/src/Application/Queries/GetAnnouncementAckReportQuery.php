<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Feed\Application\Queries;

use FlexChassis\Kernel\Problem\{DomainProblem, ProblemCategory};
use FlexCrm\Modules\Feed\Application\Dto\{AckRecipientStatusDto, GetAnnouncementAckReportInput, GetAnnouncementAckReportOutput};
use FlexCrm\Modules\Feed\Application\Ports\AnnouncementTargets;
use FlexCrm\Sdk\Attributes\{ExposeMcp, ExposeRest, ExposeWire, HitlPolicy, HttpMethod, IdempotencyPolicy, Operation, RequiresEntitlement, RequiresPermission};
use FlexCrm\Sdk\Operations\OperationContext;
use Ramsey\Uuid\Uuid;

#[Operation(
    id: 'feed.announcements.get_ack_report',
    mutation: false,
    idempotency: IdempotencyPolicy::NONE,
    hitl: HitlPolicy::NONE,
    transactional: false,
    summary: 'Inspect acknowledgement compliance for a company announcement.',
)]
#[ExposeRest(method: HttpMethod::GET, path: '/api/v1/feed/posts/{postId}/ack-report')]
#[ExposeWire(path: '/internal/v1/feed/announcements/get-ack-report', allowedCallers: ['feed', 'ai'], mutation: false)]
#[ExposeMcp(name: 'feed_get_ack_report', description: 'Get acknowledgement status report for a company announcement.', readOnlyHint: true)]
#[RequiresPermission('feed.post.publish_company')]
#[RequiresEntitlement(featureKey: 'feed.core.enabled', appSlot: 'plan:base')]
final readonly class GetAnnouncementAckReportQuery
{
    public function __construct(private ?AnnouncementTargets $targets = null) {}

    #[\NoDiscard]
    public function execute(GetAnnouncementAckReportInput $input, OperationContext $ctx): GetAnnouncementAckReportOutput
    {
        if (!Uuid::isValid($input->postId)) {
            throw new DomainProblem(ProblemCategory::Validation, 'feed.invalid_post_id', 'Announcement postId must be a valid UUID.');
        }
        if ($this->targets === null) {
            throw new DomainProblem(ProblemCategory::Unavailable, 'feed.targets_unavailable', 'Announcement targets port is unavailable.');
        }

        $report = $this->targets->report($input->postId, $input->cursor);
        $recipients = array_map(
            static fn (object|array $row): AckRecipientStatusDto => new AckRecipientStatusDto(
                (string) ($row->recipient_id ?? $row['recipient_id'] ?? ''),
                ($row->acknowledged_at ?? $row['acknowledged_at'] ?? null) !== null
                    ? (string) ($row->acknowledged_at ?? $row['acknowledged_at'])
                    : null,
            ),
            $report['items'] ?? [],
        );

        return new GetAnnouncementAckReportOutput(
            $input->postId,
            (int) ($report['total_targets'] ?? count($recipients)),
            (int) ($report['acknowledged_count'] ?? 0),
            array_values($recipients),
            $report['next_cursor'] ?? null,
        );
    }
}
