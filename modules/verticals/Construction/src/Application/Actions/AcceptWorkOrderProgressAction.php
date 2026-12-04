<?php

declare(strict_types=1);

namespace FlexCrm\Verticals\Construction\Application\Actions;

use Brick\Math\BigDecimal;
use Closure;
use DateTimeImmutable;
use DateTimeZone;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Problem\ProblemCategory;
use FlexCrm\Sdk\Attributes\ExposeRest;
use FlexCrm\Sdk\Attributes\FromRoute;
use FlexCrm\Sdk\Attributes\HitlPolicy;
use FlexCrm\Sdk\Attributes\HttpMethod;
use FlexCrm\Sdk\Attributes\IdempotencyPolicy;
use FlexCrm\Sdk\Attributes\Operation;
use FlexCrm\Sdk\Attributes\RequiresEntitlement;
use FlexCrm\Sdk\Attributes\RequiresPermission;
use FlexCrm\Sdk\Operations\OperationContext;
use FlexCrm\Verticals\Construction\Domain\Contracts\WorkOrderRepository;

final readonly class AcceptWorkOrderProgressInput
{
    public function __construct(
        #[FromRoute('progressId')]
        public string $progressId,
        public string $decision,
        public ?string $acceptedQuantityFixed6 = null,
        public ?string $reviewComment = null,
    ) {}
}

final readonly class AcceptWorkOrderProgressOutput
{
    public function __construct(
        public string $progressId,
        public string $acceptanceStatus,
        public ?string $acceptedQuantityFixed6,
    ) {}
}

#[Operation(
    id: 'construction.work_orders.accept_progress',
    mutation: true,
    idempotency: IdempotencyPolicy::REQUIRED_JCS_24H,
    hitl: HitlPolicy::NONE,
    transactional: true,
    defaultTimeoutMs: 4000,
    summary: 'Accept, partially accept, or reject submitted KS-6a work order progress.',
)]
#[ExposeRest(method: HttpMethod::POST, path: '/api/v1/apps/construction/work-orders/progress/{progressId}/accept', successStatus: 200)]
#[RequiresEntitlement(appSlot: 'app:construction', requiresUserSeat: true)]
#[RequiresPermission(permissionKey: 'construction.work_orders.accept_progress', resourceParam: 'progressId', entityType: 'construction.work_order')]
final readonly class AcceptWorkOrderProgressAction
{
    /**
     * @param ?Closure(): DateTimeImmutable $clock
     */
    public function __construct(
        private WorkOrderRepository $workOrders,
        private ?Closure $clock = null,
    ) {}

    #[\NoDiscard]
    public function execute(AcceptWorkOrderProgressInput $input, OperationContext $ctx): AcceptWorkOrderProgressOutput
    {
        if (! $ctx->hasLicensedAppSlot('app:construction')) {
            throw new DomainProblem(
                category: ProblemCategory::EntitlementRequired,
                errorCode: 'entitlements.app_seat_required',
                detail: 'Accepting work order progress requires an active personal app:construction seat.',
                httpStatusOverride: 403,
            );
        }

        $companyId = $ctx->activeCompanyId?->value ?? throw new DomainProblem(
            category: ProblemCategory::Authorization,
            errorCode: 'construction.active_company_required',
            detail: 'Active company context is required.',
        );

        if (! in_array($input->decision, ['accepted', 'partially_accepted', 'rejected'], true)) {
            throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'construction.invalid_acceptance_decision',
                detail: 'Decision must be accepted, partially_accepted, or rejected.',
            );
        }

        $progress = $this->workOrders->findProgressById($ctx->accountId->value, $companyId, $input->progressId, forUpdate: true);
        if ($progress === null) {
            throw new DomainProblem(
                category: ProblemCategory::NotFound,
                errorCode: 'construction.progress_not_found',
                detail: sprintf('Work order progress "%s" was not found.', $input->progressId),
            );
        }

        $acceptedQty = match ($input->decision) {
            'accepted' => $input->acceptedQuantityFixed6 ?? $progress->reportedQuantityFixed6,
            'partially_accepted' => $input->acceptedQuantityFixed6 ?? throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'construction.missing_accepted_quantity',
                detail: 'partially_accepted requires an explicit acceptedQuantityFixed6.',
            ),
            'rejected' => '0.000000',
        };

        if (BigDecimal::of($acceptedQty)->isGreaterThan(BigDecimal::of($progress->reportedQuantityFixed6))) {
            throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'construction.accepted_exceeds_reported',
                detail: 'acceptedQuantityFixed6 cannot exceed reportedQuantityFixed6.',
            );
        }

        $now = $this->clock !== null ? ($this->clock)() : new DateTimeImmutable('now', new DateTimeZone('UTC'));
        $reviewed = $progress->review(
            acceptanceStatus: $input->decision,
            acceptedQuantityFixed6: $acceptedQty,
            reviewedBy: $ctx->actorUserId->value,
            reviewedAt: $now,
            reviewComment: $input->reviewComment,
        );
        $this->workOrders->saveProgress($reviewed);

        return new AcceptWorkOrderProgressOutput(
            progressId: $reviewed->id,
            acceptanceStatus: $reviewed->acceptanceStatus,
            acceptedQuantityFixed6: $reviewed->acceptedQuantityFixed6,
        );
    }
}
