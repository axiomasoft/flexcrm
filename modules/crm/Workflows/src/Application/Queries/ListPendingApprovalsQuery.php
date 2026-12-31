<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Workflows\Application\Queries;

use FlexCMS\Kernel\Problem\DomainProblem;
use FlexCMS\Kernel\Problem\ProblemCategory;
use FlexCrm\Modules\Workflows\Domain\Contracts\ApprovalBallotRepository;
use FlexCMS\Sdk\Attributes\ExposeMcp;
use FlexCMS\Sdk\Attributes\ExposeRest;
use FlexCMS\Sdk\Attributes\ExposeWire;
use FlexCMS\Sdk\Attributes\FromQuery;
use FlexCMS\Sdk\Attributes\HitlPolicy;
use FlexCMS\Sdk\Attributes\HttpMethod;
use FlexCMS\Sdk\Attributes\IdempotencyPolicy;
use FlexCMS\Sdk\Attributes\Operation;
use FlexCMS\Sdk\Attributes\RequiresEntitlement;
use FlexCMS\Sdk\Attributes\RequiresPermission;
use FlexCMS\Sdk\Operations\OperationContext;

final readonly class ListPendingApprovalsInput
{
    public function __construct(
        #[FromQuery]
        public int $limit = 50,
    ) {}
}

final readonly class PendingApprovalBallotOutput
{
    public function __construct(
        public string $ballotId,
        public string $executionId,
        public string $stepKey,
        public string $requesterUserId,
        public string $approverUserId,
        public ?string $delegatedFromId,
        public int $weight,
    ) {}
}

final readonly class ListPendingApprovalsOutput
{
    /**
     * @param list<PendingApprovalBallotOutput> $approvals
     */
    public function __construct(
        public array $approvals,
        public int $total,
    ) {}
}

#[Operation(
    id: 'workflows.approvals.list_pending',
    mutation: false,
    idempotency: IdempotencyPolicy::NONE,
    hitl: HitlPolicy::NONE,
    transactional: true,
    defaultTimeoutMs: 5000,
    summary: 'List pending approval ballots assigned to the current actor.',
)]
#[ExposeRest(method: HttpMethod::GET, path: '/api/v1/workflows/approvals/pending')]
#[ExposeWire(path: '/internal/v1/workflows/approvals/list-pending', allowedCallers: ['crm', 'ai'], mutation: false)]
#[ExposeMcp(
    name: 'workflows_list_pending_approvals',
    description: 'List pending workflow approval ballots awaiting decision from the current user.',
    readOnlyHint: true,
    idempotentHint: true,
)]
#[RequiresPermission(permissionKey: 'workflows.approval.view')]
#[RequiresEntitlement(featureKey: 'workflows.core.enabled', appSlot: 'plan:base')]
final readonly class ListPendingApprovalsQuery
{
    public function __construct(
        private ApprovalBallotRepository $ballots,
    ) {}

    #[\NoDiscard]
    public function execute(ListPendingApprovalsInput $input, OperationContext $ctx): ListPendingApprovalsOutput
    {
        $companyId = $ctx->activeScopeId?->value ?? throw new DomainProblem(
            category: ProblemCategory::Authorization,
            errorCode: 'workflows.active_company_required',
            detail: 'Active company context is required.',
        );

        $limit = max(1, min(100, $input->limit));
        $items = $this->ballots->listPendingForApprover($companyId, $ctx->actorId->value, $limit);
        $mapped = array_map(
            static fn ($b): PendingApprovalBallotOutput => new PendingApprovalBallotOutput(
                ballotId: $b->id,
                executionId: $b->executionId,
                stepKey: $b->stepKey,
                requesterUserId: $b->requesterUserId,
                approverUserId: $b->approverUserId,
                delegatedFromId: $b->delegatedFromId,
                weight: $b->weight,
            ),
            $items,
        );

        return new ListPendingApprovalsOutput(
            approvals: $mapped,
            total: count($mapped),
        );
    }
}
