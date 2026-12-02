<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Feed\Application\Queries;

use FlexChassis\Kernel\Problem\{DomainProblem, ProblemCategory};
use FlexCrm\Modules\Feed\Application\Dto\{FeedEntitySummaryDto, GetFeedSummaryBatchInput, GetFeedSummaryBatchOutput};
use FlexCrm\Modules\Feed\Application\Support\FeedOperationScope;
use FlexCrm\Modules\Feed\Contracts\FeedStreamQueryPort;
use FlexCrm\Sdk\Attributes\{ExposeWire, HitlPolicy, IdempotencyPolicy, Operation, RequiresEntitlement, RequiresPermission};
use FlexCrm\Sdk\Operations\OperationContext;

#[Operation(
    id: 'feed.entities.get_summary_batch',
    mutation: false,
    idempotency: IdempotencyPolicy::NONE,
    hitl: HitlPolicy::NONE,
    transactional: false,
    summary: 'Batch-resolve FLS-projected summaries for 1..100 feed entities.',
)]
#[ExposeWire(path: '/internal/v1/feed/entities/get-summary-batch', allowedCallers: ['crm', 'files', 'messenger', 'ai'], mutation: false)]
#[RequiresPermission('wire.entities.get_summary')]
#[RequiresEntitlement(appSlot: 'plan:base')]
final readonly class GetFeedSummaryBatchQuery
{
    public function __construct(private ?FeedStreamQueryPort $stream = null) {}

    #[\NoDiscard]
    public function execute(GetFeedSummaryBatchInput $input, OperationContext $ctx): GetFeedSummaryBatchOutput
    {
        if ($input->items === [] || count($input->items) > 100) {
            throw new DomainProblem(ProblemCategory::Validation, 'feed.invalid_batch_size', 'Entity summary batch requires between 1 and 100 items.');
        }
        if ($this->stream === null) {
            throw new DomainProblem(ProblemCategory::Unavailable, 'feed.entity_authority_unavailable', 'Feed EntityAuthority is unavailable.');
        }

        $ids = array_values(array_map(static fn ($ref): string => $ref->entityId, $input->items));
        $meta = $this->stream->batchMeta(FeedOperationScope::access($ctx), $ids);
        $summaries = array_map(
            static function ($ref) use ($meta): FeedEntitySummaryDto {
                $row = $meta[$ref->entityId] ?? null;

                return $row === null
                    ? new FeedEntitySummaryDto($ref->entityType, $ref->entityId, '', '', false)
                    : new FeedEntitySummaryDto(
                        $ref->entityType,
                        $ref->entityId,
                        (string) ($row['title'] ?? ''),
                        mb_substr((string) ($row['body_plain'] ?? ''), 0, 140),
                        true,
                    );
            },
            $input->items,
        );

        return new GetFeedSummaryBatchOutput($summaries);
    }
}
