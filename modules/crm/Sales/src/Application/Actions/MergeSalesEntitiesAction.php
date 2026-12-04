<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Sales\Application\Actions;

use FlexCrm\Modules\Sales\Application\Services\DeduplicationMergeService;
use FlexCrm\Sdk\Attributes\ExposeMcp;
use FlexCrm\Sdk\Attributes\ExposeRest;
use FlexCrm\Sdk\Attributes\ExposeWire;
use FlexCrm\Sdk\Attributes\HitlPolicy;
use FlexCrm\Sdk\Attributes\HttpMethod;
use FlexCrm\Sdk\Attributes\IdempotencyPolicy;
use FlexCrm\Sdk\Attributes\Operation;
use FlexCrm\Sdk\Attributes\RequiresEntitlement;
use FlexCrm\Sdk\Attributes\RequiresPermission;
use FlexCrm\Sdk\Operations\OperationContext;

final readonly class MergeSalesEntitiesInput
{
    public function __construct(
        public string $entityKind,
        public string $sourceId,
        public string $targetId,
        public bool $dryRun = true,
        public ?string $dryRunPlanDigest = null,
    ) {}
}

final readonly class MergeSalesEntitiesOutput
{
    /**
     * @param list<string> $lockOrderUuids
     * @param list<string> $emittedEvents
     */
    public function __construct(
        public bool $dryRun,
        public string $entityKind,
        public string $sourceId,
        public string $targetId,
        public array $lockOrderUuids,
        public string $dryRunPlanDigest,
        public ?string $redirectId = null,
        public ?int $survivingVersion = null,
        public array $emittedEvents = [],
    ) {}
}

#[Operation(
    id: 'sales.entities.merge',
    mutation: true,
    idempotency: IdempotencyPolicy::REQUIRED_JCS_24H,
    hitl: HitlPolicy::REQUIRED_CONFIRMATION_GATE,
    transactional: true,
    defaultTimeoutMs: 10000,
    summary: 'Two-phase destructive counterparty merge with dry_run plan, ascending UUID FOR NO KEY UPDATE locking, and merge redirects.',
)]
#[ExposeRest(method: HttpMethod::POST, path: '/api/v1/sales/entities/merge')]
#[ExposeWire(path: '/internal/v1/sales/entities/merge', allowedCallers: ['crm', 'ai'], mutation: true)]
#[ExposeMcp(
    name: 'sales_merge_entities',
    description: 'Merge duplicate Sales companies or contacts (requires dry_run plan + HITL ConfirmationGate).',
    readOnlyHint: false,
    destructiveHint: true,
    idempotentHint: false,
)]
#[RequiresPermission(permissionKey: 'sales.entity.merge')]
#[RequiresEntitlement(featureKey: 'sales.core.enabled', appSlot: 'plan:base')]
final readonly class MergeSalesEntitiesAction
{
    public function __construct(
        private DeduplicationMergeService $mergeService,
    ) {}

    #[\NoDiscard]
    public function execute(MergeSalesEntitiesInput $input, OperationContext $ctx): MergeSalesEntitiesOutput
    {
        $res = $this->mergeService->executeMerge(
            entityKind: $input->entityKind,
            sourceId: $input->sourceId,
            targetId: $input->targetId,
            dryRun: $input->dryRun,
            dryRunPlanDigest: $input->dryRunPlanDigest,
            ctx: $ctx,
        );

        return new MergeSalesEntitiesOutput(
            dryRun: $res['dry_run'],
            entityKind: $res['entity_kind'],
            sourceId: $res['source_id'],
            targetId: $res['target_id'],
            lockOrderUuids: $res['lock_order_uuids'],
            dryRunPlanDigest: $res['dry_run_plan_digest'],
            redirectId: $res['redirect_id'],
            survivingVersion: $res['surviving_version'],
            emittedEvents: $res['emitted_events'],
        );
    }
}
