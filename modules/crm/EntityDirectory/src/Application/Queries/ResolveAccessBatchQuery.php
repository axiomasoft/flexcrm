<?php

declare(strict_types=1);

namespace FlexCrm\Modules\EntityDirectory\Application\Queries;

use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Problem\ProblemCategory;
use FlexCrm\Modules\EntityDirectory\Application\Dto\EntityAccessDecisionItemDto;
use FlexCrm\Modules\EntityDirectory\Application\Services\EntityAuthorityService;
use FlexCrm\Sdk\Attributes\ExposeWire;
use FlexCrm\Sdk\Attributes\HitlPolicy;
use FlexCrm\Sdk\Attributes\IdempotencyPolicy;
use FlexCrm\Sdk\Attributes\Operation;
use FlexCrm\Sdk\Attributes\RequiresEntitlement;
use FlexCrm\Sdk\Attributes\RequiresPermission;
use FlexCrm\Sdk\Operations\OperationContext;

/**
 * EntityAuthority #1 (S01 §3, CF-10): batched access resolution for discussion / drive / feed / RAG / relation binds.
 */
#[Operation(
    id: 'entities.resolve_access_batch',
    mutation: false,
    idempotency: IdempotencyPolicy::NONE,
    hitl: HitlPolicy::NONE,
    transactional: true,
    defaultTimeoutMs: 2000,
    summary: 'Resolve access of 1..100 entities for the signed actor (anti-oracle, WireDeadlineBudget >= 201ms caller / >= 151ms receiver).',
)]
#[ExposeWire(
    path: '/internal/v1/entities/authority/resolve-access-batch',
    allowedCallers: ['files', 'messenger', 'feed', 'ai'],
    mutation: false,
)]
#[RequiresPermission('wire.entities.resolve_access')]
#[RequiresEntitlement(appSlot: 'plan:base')]
final readonly class ResolveAccessBatchQuery
{
    public function __construct(
        private EntityAuthorityService $authority,
    ) {}

    #[\NoDiscard]
    public function execute(ResolveAccessBatchInput $input, OperationContext $ctx): ResolveAccessBatchOutput
    {
        EntityAuthorityService::assertBatchSize(count($input->items));
        if (! in_array($input->purpose, EntityAuthorityService::PURPOSES, true)) {
            throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'entities.validation_failed',
                detail: sprintf('Unknown EntityAuthority purpose "%s".', $input->purpose),
                httpStatusOverride: 400,
            );
        }
        $this->authority->admitInbound($ctx);

        $items = [];
        foreach ($input->items as $raw) {
            $items[] = EntityAuthorityService::parseRequestItem($raw);
        }

        $results = [];
        foreach ($this->authority->resolveAccess($items, $ctx) as $decision) {
            $results[] = EntityAccessDecisionItemDto::fromArray(EntityAuthorityService::decisionPayload($decision));
        }

        return new ResolveAccessBatchOutput($results);
    }
}
