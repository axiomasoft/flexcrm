<?php

declare(strict_types=1);

namespace FlexCrm\Verticals\Construction\Application\Actions;

use Closure;
use DateTimeImmutable;
use DateTimeZone;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Problem\ProblemCategory;
use FlexCrm\Sdk\Attributes\ExposeMcp;
use FlexCrm\Sdk\Attributes\ExposeRest;
use FlexCrm\Sdk\Attributes\FromRoute;
use FlexCrm\Sdk\Attributes\HitlPolicy;
use FlexCrm\Sdk\Attributes\HttpMethod;
use FlexCrm\Sdk\Attributes\IdempotencyPolicy;
use FlexCrm\Sdk\Attributes\Operation;
use FlexCrm\Sdk\Attributes\RequiresEntitlement;
use FlexCrm\Sdk\Attributes\RequiresPermission;
use FlexCrm\Sdk\Operations\OperationContext;
use FlexCrm\Verticals\Construction\Domain\Contracts\EstimateRepository;

final readonly class ApproveEstimateInput
{
    public function __construct(
        #[FromRoute('id')]
        public string $estimateId,
    ) {}
}

final readonly class ApproveEstimateOutput
{
    public function __construct(
        public string $estimateId,
        public string $status,
        public string $approvedBy,
    ) {}
}

#[Operation(
    id: 'construction.estimates.approve',
    mutation: true,
    idempotency: IdempotencyPolicy::REQUIRED_JCS_24H,
    hitl: HitlPolicy::REQUIRED_CONFIRMATION_GATE,
    transactional: true,
    defaultTimeoutMs: 4000,
    summary: 'Approve a validated construction estimate for work orders and KS-2 closure.',
)]
#[ExposeRest(method: HttpMethod::POST, path: '/api/v1/apps/construction/estimates/{id}/approve', successStatus: 200)]
#[ExposeMcp(
    name: 'construction_approve_estimate',
    description: 'Approve a validated construction estimate for work orders and KS-2 closure (requires confirmation).',
    idempotentHint: true,
)]
#[RequiresEntitlement(appSlot: 'app:construction', requiresUserSeat: true)]
#[RequiresPermission(permissionKey: 'construction.estimates.approve', resourceParam: 'estimateId', entityType: 'construction.estimate')]
final readonly class ApproveEstimateAction
{
    /**
     * @param ?Closure(): DateTimeImmutable $clock
     */
    public function __construct(
        private EstimateRepository $estimates,
        private ?Closure $clock = null,
    ) {}

    #[\NoDiscard]
    public function execute(ApproveEstimateInput $input, OperationContext $ctx): ApproveEstimateOutput
    {
        if (! $ctx->hasLicensedAppSlot('app:construction')) {
            throw new DomainProblem(
                category: ProblemCategory::EntitlementRequired,
                errorCode: 'entitlements.app_seat_required',
                detail: 'Approving estimates requires an active personal app:construction seat.',
                httpStatusOverride: 403,
            );
        }

        $companyId = $ctx->activeCompanyId?->value ?? throw new DomainProblem(
            category: ProblemCategory::Authorization,
            errorCode: 'construction.active_company_required',
            detail: 'Active company context is required.',
        );

        $estimate = $this->estimates->findById($ctx->accountId->value, $companyId, $input->estimateId, forUpdate: true);
        if ($estimate === null) {
            throw new DomainProblem(
                category: ProblemCategory::NotFound,
                errorCode: 'construction.estimate_not_found',
                detail: sprintf('Estimate "%s" was not found.', $input->estimateId),
            );
        }

        if ($estimate->methodology->requires421PrAudit()
            && ! in_array($estimate->validation421PrStatus, ['passed', 'passed_with_warnings'], true)) {
            throw new DomainProblem(
                category: ProblemCategory::Conflict,
                errorCode: 'construction.estimate_not_validated_421pr',
                detail: 'Estimate must pass 421/pr validation before approval.',
                context: ['validation_421pr_status' => $estimate->validation421PrStatus],
            );
        }

        $now = $this->clock !== null ? ($this->clock)() : new DateTimeImmutable('now', new DateTimeZone('UTC'));
        $approved = $estimate->approve($ctx->actorUserId->value, $now);
        $this->estimates->saveEstimate($approved);

        return new ApproveEstimateOutput(
            estimateId: $approved->id,
            status: $approved->status,
            approvedBy: $ctx->actorUserId->value,
        );
    }
}
