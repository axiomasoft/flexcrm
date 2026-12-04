<?php

declare(strict_types=1);

namespace FlexCrm\Verticals\Construction\Application\Queries;

use Closure;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Problem\ProblemCategory;
use FlexCrm\Sdk\Attributes\ExposeMcp;
use FlexCrm\Sdk\Attributes\HitlPolicy;
use FlexCrm\Sdk\Attributes\IdempotencyPolicy;
use FlexCrm\Sdk\Attributes\Operation;
use FlexCrm\Sdk\Attributes\RequiresEntitlement;
use FlexCrm\Sdk\Attributes\RequiresPermission;
use FlexCrm\Sdk\Operations\OperationContext;

final readonly class ProposeSmetaRepairInput
{
    public function __construct(
        public string $estimateId,
        public string $estimateItemId,
        public string $findingCode,
    ) {}
}

final readonly class ProposeSmetaRepairOutput
{
    public function __construct(
        public string $estimateId,
        public string $proposalDigest,
        public string $suggestedNormativeCode,
        public string $rationale,
    ) {}
}

#[Operation(
    id: 'construction.estimates.propose_repair',
    mutation: false,
    idempotency: IdempotencyPolicy::NONE,
    hitl: HitlPolicy::NONE,
    transactional: false,
    defaultTimeoutMs: 5000,
    summary: 'Generate a read-only repair proposal for an Order 421/pr estimate finding without mutating rows.',
)]
#[ExposeMcp(
    name: 'construction_propose_smeta_repair',
    description: 'Draft a non-mutating repair proposal for a 421/pr estimate finding ready for HITL review.',
    readOnlyHint: true,
)]
#[RequiresEntitlement(appSlot: 'app:construction', requiresUserSeat: true)]
#[RequiresPermission('construction.estimates.validate', resourceParam: 'estimateId', entityType: 'construction.estimate')]
final readonly class ProposeSmetaRepairQuery
{
    /**
     * @param ?Closure(string, string, string, string, string): array{digest: string, code: string, rationale: string} $repairProposer
     */
    public function __construct(
        private ?Closure $repairProposer = null,
    ) {}

    #[\NoDiscard]
    public function execute(ProposeSmetaRepairInput $in, OperationContext $ctx): ProposeSmetaRepairOutput
    {
        if (! $ctx->hasLicensedAppSlot('app:construction')) {
            throw new DomainProblem(
                category: ProblemCategory::EntitlementRequired,
                errorCode: 'entitlements.app_seat_required',
                detail: 'Proposing smeta repairs requires an active app:construction seat.',
                httpStatusOverride: 403,
            );
        }

        $companyId = $ctx->activeCompanyId?->value ?? throw new DomainProblem(
            category: ProblemCategory::Authorization,
            errorCode: 'construction.active_company_required',
            detail: 'Active company context is required.',
        );

        if ($this->repairProposer === null) {
            throw new DomainProblem(
                category: ProblemCategory::Internal,
                errorCode: 'construction.repair_proposer_unbound',
                detail: 'Smeta repair proposer is not bound.',
            );
        }

        $res = ($this->repairProposer)($ctx->accountId->value, $companyId, $in->estimateId, $in->estimateItemId, $in->findingCode);

        return new ProposeSmetaRepairOutput(
            estimateId: $in->estimateId,
            proposalDigest: $res['digest'],
            suggestedNormativeCode: $res['code'],
            rationale: $res['rationale'],
        );
    }
}
