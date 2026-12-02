<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Feed\Application\Queries;

use FlexChassis\Kernel\Problem\{DomainProblem, ProblemCategory};
use FlexCrm\Modules\Feed\Application\Dto\{FeedEntityAccessDecisionDto, ResolveFeedAccessBatchInput, ResolveFeedAccessBatchOutput};
use FlexCrm\Modules\Feed\Application\Ports\FeedActivityAccess;
use FlexCrm\Modules\Feed\Application\Support\FeedOperationScope;
use FlexCrm\Sdk\Attributes\{ExposeWire, HitlPolicy, IdempotencyPolicy, Operation, RequiresEntitlement, RequiresPermission};
use FlexCrm\Sdk\Operations\OperationContext;

#[Operation(
    id: 'feed.entities.resolve_access_batch',
    mutation: false,
    idempotency: IdempotencyPolicy::NONE,
    hitl: HitlPolicy::NONE,
    transactional: false,
    summary: 'Batch-resolve EntityAuthority access decisions for 1..100 feed entities.',
)]
#[ExposeWire(path: '/internal/v1/feed/entities/resolve-access-batch', allowedCallers: ['crm', 'files', 'messenger', 'ai'], mutation: false)]
#[RequiresPermission('wire.entities.resolve_access')]
#[RequiresEntitlement(appSlot: 'plan:base')]
final readonly class ResolveFeedAccessBatchQuery
{
    public function __construct(private ?FeedActivityAccess $access = null) {}

    #[\NoDiscard]
    public function execute(ResolveFeedAccessBatchInput $input, OperationContext $ctx): ResolveFeedAccessBatchOutput
    {
        if ($input->items === [] || count($input->items) > 100) {
            throw new DomainProblem(ProblemCategory::Validation, 'feed.invalid_batch_size', 'Entity access batch requires between 1 and 100 items.');
        }
        if ($this->access === null) {
            throw new DomainProblem(ProblemCategory::Unavailable, 'feed.entity_authority_unavailable', 'Feed EntityAuthority is unavailable.');
        }

        $entries = array_map(
            static fn ($ref): array => ['entity_type' => $ref->entityType, 'entity_id' => $ref->entityId],
            $input->items,
        );
        $allowed = $this->access->filter(FeedOperationScope::access($ctx), $entries);
        $allowedSet = [];
        foreach ($allowed as $entry) {
            $allowedSet[($entry['entity_type'] ?? '').':'.($entry['entity_id'] ?? '')] = true;
        }

        $decisions = array_map(
            static function ($ref) use ($allowedSet): FeedEntityAccessDecisionDto {
                $ok = $allowedSet[$ref->entityType.':'.$ref->entityId] ?? false;

                return new FeedEntityAccessDecisionDto($ref->entityType, $ref->entityId, $ok, $ok ? null : 'access_denied');
            },
            $input->items,
        );

        return new ResolveFeedAccessBatchOutput($decisions);
    }
}
