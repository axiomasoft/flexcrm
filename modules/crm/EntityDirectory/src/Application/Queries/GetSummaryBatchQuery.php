<?php

declare(strict_types=1);

namespace FlexCrm\Modules\EntityDirectory\Application\Queries;

use FlexCrm\Modules\EntityDirectory\Application\Services\EntityAuthorityService;
use FlexCrm\Modules\EntityDirectory\Presentation\Projection\EntitySummaryProjector;
use FlexCMS\Sdk\Attributes\ExposeWire;
use FlexCMS\Sdk\Attributes\HitlPolicy;
use FlexCMS\Sdk\Attributes\IdempotencyPolicy;
use FlexCMS\Sdk\Attributes\Operation;
use FlexCMS\Sdk\Attributes\RequiresEntitlement;
use FlexCMS\Sdk\Attributes\RequiresPermission;
use FlexCMS\Sdk\Entity\EntityRef;
use FlexCMS\Sdk\Operations\OperationContext;

/**
 * EntityAuthority #2 (S01 §3): FLS-projected preview cards for timelines, chats, links and global search.
 * With `plan:base` but without the paid vertical slot the card degrades to a RedactedEntityBadge (never 403).
 */
#[Operation(
    id: 'entities.get_summary_batch',
    mutation: false,
    idempotency: IdempotencyPolicy::NONE,
    hitl: HitlPolicy::NONE,
    transactional: true,
    defaultTimeoutMs: 2000,
    summary: 'Return FLS-projected preview cards (or RedactedEntityBadge) for 1..100 entities.',
)]
#[ExposeWire(
    path: '/internal/v1/entities/authority/get-summary-batch',
    allowedCallers: ['files', 'messenger', 'feed', 'ai'],
    mutation: false,
)]
#[RequiresPermission('wire.entities.get_summary')]
#[RequiresEntitlement(appSlot: 'plan:base')]
final readonly class GetSummaryBatchQuery
{
    public function __construct(
        private EntityAuthorityService $authority,
        private EntitySummaryProjector $projector = new EntitySummaryProjector(),
    ) {}

    #[\NoDiscard]
    public function execute(GetSummaryBatchInput $input, OperationContext $ctx): GetSummaryBatchOutput
    {
        EntityAuthorityService::assertBatchSize(count($input->items));
        $this->authority->admitInbound($ctx);

        $refs = [];
        foreach ($input->items as $raw) {
            $item = EntityAuthorityService::parseRequestItem($raw, allowMinAclVersion: false);
            $refs[] = new EntityRef($item->type, $item->id);
        }

        return $this->projector->projectBatch($this->authority->summaries($refs, $ctx));
    }
}
