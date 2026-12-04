<?php

declare(strict_types=1);

namespace FlexCrm\Modules\EntityDirectory\Application\Queries;

use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Problem\ProblemCategory;
use FlexCrm\Modules\EntityDirectory\Application\Services\EntityAuthorityService;
use FlexCrm\Sdk\Attributes\ExposeMcp;
use FlexCrm\Sdk\Attributes\HitlPolicy;
use FlexCrm\Sdk\Attributes\IdempotencyPolicy;
use FlexCrm\Sdk\Attributes\Operation;
use FlexCrm\Sdk\Attributes\RequiresEntitlement;
use FlexCrm\Sdk\Attributes\RequiresPermission;
use FlexCrm\Sdk\Entity\EntityAccessRequestItem;
use FlexCrm\Sdk\Operations\OperationContext;

final readonly class GetEntitySummaryInput
{
    public function __construct(
        public string $entityTypeKey,
        public string $entityId,
    ) {}
}

final readonly class GetEntitySummaryOutput
{
    public function __construct(
        public string $entityTypeKey,
        public string $entityId,
        public string $title,
        public ?string $status,
        public bool $visible,
    ) {}
}

#[Operation(
    id: 'entities.records.get_summary',
    mutation: false,
    idempotency: IdempotencyPolicy::NONE,
    hitl: HitlPolicy::NONE,
    transactional: true,
    summary: 'Resolve a safe summary card for a single entity record after EntityAuthority filtering.',
)]
#[ExposeMcp(
    name: 'entities_get_summary',
    description: 'Read safe summary card fields of a CRM entity if visible to the active role.',
    readOnlyHint: true,
)]
#[RequiresPermission('entities.record.view')]
#[RequiresEntitlement(featureKey: 'ai.mcp.enabled', appSlot: 'plan:base')]
final readonly class GetEntitySummaryQuery
{
    public function __construct(
        private EntityAuthorityService $authority,
    ) {}

    #[\NoDiscard]
    public function execute(GetEntitySummaryInput $in, OperationContext $ctx): GetEntitySummaryOutput
    {
        $item = new EntityAccessRequestItem($in->entityTypeKey, $in->entityId);
        $resolved = $this->authority->getSummaryBatch($ctx, [$item]);
        $first = $resolved[0] ?? null;

        if ($first === null || ! $first->visible) {
            throw new DomainProblem(
                category: ProblemCategory::NotFound,
                errorCode: 'entities.not_found_or_denied',
                detail: 'Entity record was not found or is not accessible.',
                httpStatusOverride: 404,
            );
        }

        $title = is_array($first->summary) ? (string) ($first->summary['title'] ?? '') : '';
        $status = is_array($first->summary) && is_string($first->summary['status'] ?? null)
            ? $first->summary['status']
            : null;

        return new GetEntitySummaryOutput(
            entityTypeKey: $first->entityType,
            entityId: $first->entityId,
            title: $title,
            status: $status,
            visible: true,
        );
    }
}
