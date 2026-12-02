<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Feed\Application\Queries;

use FlexChassis\Kernel\Problem\{DomainProblem, ProblemCategory};
use FlexCrm\Modules\Feed\Application\Dto\{CheckFeedExistBatchInput, CheckFeedExistBatchOutput, FeedEntityExistenceDto};
use FlexCrm\Modules\Feed\Application\Support\FeedOperationScope;
use FlexCrm\Modules\Feed\Contracts\FeedStreamQueryPort;
use FlexCrm\Sdk\Attributes\{ExposeWire, HitlPolicy, IdempotencyPolicy, Operation, RequiresEntitlement, RequiresPermission};
use FlexCrm\Sdk\Operations\OperationContext;

#[Operation(
    id: 'feed.entities.exists_batch',
    mutation: false,
    idempotency: IdempotencyPolicy::NONE,
    hitl: HitlPolicy::NONE,
    transactional: false,
    summary: 'Batch-check existence for 1..100 feed entities.',
)]
#[ExposeWire(path: '/internal/v1/feed/entities/exists-batch', allowedCallers: ['crm', 'files', 'messenger', 'ai', 'central'], mutation: false)]
#[RequiresPermission('wire.entities.exists')]
#[RequiresEntitlement(appSlot: 'plan:base')]
final readonly class CheckFeedExistBatchQuery
{
    public function __construct(private ?FeedStreamQueryPort $stream = null) {}

    #[\NoDiscard]
    public function execute(CheckFeedExistBatchInput $input, OperationContext $ctx): CheckFeedExistBatchOutput
    {
        if ($input->items === [] || count($input->items) > 100) {
            throw new DomainProblem(ProblemCategory::Validation, 'feed.invalid_batch_size', 'Entity existence batch requires between 1 and 100 items.');
        }
        if ($this->stream === null) {
            throw new DomainProblem(ProblemCategory::Unavailable, 'feed.entity_authority_unavailable', 'Feed EntityAuthority is unavailable.');
        }

        $ids = array_values(array_map(static fn ($ref): string => $ref->entityId, $input->items));
        $meta = $this->stream->batchMeta(FeedOperationScope::access($ctx), $ids);
        $results = array_map(
            static fn ($ref): FeedEntityExistenceDto => new FeedEntityExistenceDto($ref->entityType, $ref->entityId, isset($meta[$ref->entityId])),
            $input->items,
        );

        return new CheckFeedExistBatchOutput($results);
    }
}
