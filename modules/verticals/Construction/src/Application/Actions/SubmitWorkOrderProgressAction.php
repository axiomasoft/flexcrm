<?php

declare(strict_types=1);

namespace FlexCrm\Verticals\Construction\Application\Actions;

use Closure;
use DateTimeImmutable;
use DateTimeZone;
use FlexChassis\Kernel\Identifiers\UuidV7;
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
use FlexCrm\Verticals\Construction\Domain\Contracts\EstimateRepository;
use FlexCrm\Verticals\Construction\Domain\Contracts\SiteContractorRepository;
use FlexCrm\Verticals\Construction\Domain\Contracts\SiteRepository;
use FlexCrm\Verticals\Construction\Domain\Contracts\WorkOrderRepository;
use FlexCrm\Verticals\Construction\Domain\Entities\WorkOrderProgress;

final readonly class SubmitWorkOrderProgressInput
{
    /**
     * @param list<string> $evidenceFileIds
     */
    public function __construct(
        #[FromRoute('id')]
        public string $workOrderId,
        public string $estimateItemId,
        public string $reportedDate,
        public string $reportedQuantityFixed6,
        public array $evidenceFileIds = [],
    ) {}
}

final readonly class SubmitWorkOrderProgressOutput
{
    public function __construct(
        public string $progressId,
        public string $workOrderId,
        public string $acceptanceStatus,
        public string $reportedQuantityFixed6,
    ) {}
}

#[Operation(
    id: 'construction.work_orders.report_progress',
    mutation: true,
    idempotency: IdempotencyPolicy::REQUIRED_JCS_24H,
    hitl: HitlPolicy::NONE,
    transactional: true,
    defaultTimeoutMs: 5000,
    summary: 'Submit KS-6a work order progress (available to internal foremen and assigned external contractors).',
)]
#[ExposeRest(method: HttpMethod::POST, path: '/api/v1/apps/construction/work-orders/{id}/progress', successStatus: 201)]
#[RequiresEntitlement(appSlot: 'app:construction', requiresUserSeat: true)]
#[RequiresEntitlement(appSlot: 'app:construction_external', requiresUserSeat: true)]
#[RequiresPermission(permissionKey: 'construction.work_orders.report_progress', resourceParam: 'workOrderId', entityType: 'construction.work_order')]
final readonly class SubmitWorkOrderProgressAction
{
    /**
     * @param ?Closure(): DateTimeImmutable $clock
     */
    public function __construct(
        private WorkOrderRepository $workOrders,
        private SiteRepository $sites,
        private EstimateRepository $estimates,
        private SiteContractorRepository $contractors,
        private ?Closure $clock = null,
    ) {}

    #[\NoDiscard]
    public function execute(SubmitWorkOrderProgressInput $input, OperationContext $ctx): SubmitWorkOrderProgressOutput
    {
        $hasInternal = $ctx->hasLicensedAppSlot('app:construction');
        $hasExternal = $ctx->hasLicensedAppSlot('app:construction_external');

        if (! $hasInternal && ! $hasExternal) {
            throw new DomainProblem(
                category: ProblemCategory::EntitlementRequired,
                errorCode: 'entitlements.app_seat_required',
                detail: 'Reporting progress requires an app:construction or app:construction_external seat.',
                httpStatusOverride: 403,
            );
        }

        $companyId = $ctx->activeCompanyId?->value ?? throw new DomainProblem(
            category: ProblemCategory::Authorization,
            errorCode: 'construction.active_company_required',
            detail: 'Active company context is required.',
        );

        $workOrder = $this->workOrders->findById($ctx->accountId->value, $companyId, $input->workOrderId, forUpdate: true);
        if ($workOrder === null) {
            throw new DomainProblem(
                category: ProblemCategory::NotFound,
                errorCode: 'construction.work_order_not_found',
                detail: sprintf('Work order "%s" was not found.', $input->workOrderId),
            );
        }

        if (! $hasInternal && $hasExternal) {
            $assignment = $this->contractors->findActiveAssignment(
                $ctx->accountId->value,
                $companyId,
                $workOrder->siteId,
                $ctx->actorUserId->value,
            );
            $site = $this->sites->findById($ctx->accountId->value, $companyId, $workOrder->siteId);
            if ($assignment === null || $site === null || ! $assignment->allowsWbsPath($site->wbsPath)) {
                throw new DomainProblem(
                    category: ProblemCategory::Authorization,
                    errorCode: 'access.assigned_object_denied',
                    detail: 'External contractor is not assigned to this construction site or WBS subtree.',
                    httpStatusOverride: 403,
                );
            }
            if ($workOrder->assigneeUserId !== $ctx->actorUserId->value) {
                throw new DomainProblem(
                    category: ProblemCategory::Authorization,
                    errorCode: 'access.assigned_object_denied',
                    detail: 'External contractor may only report progress on assigned work orders.',
                    httpStatusOverride: 403,
                );
            }
        }

        $items = $this->estimates->listItems($ctx->accountId->value, $companyId, $workOrder->estimateId);
        $matchedItem = null;
        foreach ($items as $item) {
            if ($item->id === $input->estimateItemId) {
                $matchedItem = $item;
                break;
            }
        }
        if ($matchedItem === null) {
            throw new DomainProblem(
                category: ProblemCategory::NotFound,
                errorCode: 'construction.estimate_item_not_found',
                detail: sprintf('Estimate item "%s" does not belong to work order estimate.', $input->estimateItemId),
            );
        }

        if (preg_match('/\A[0-9]{1,12}\.[0-9]{6}\z/', $input->reportedQuantityFixed6) !== 1) {
            throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'construction.invalid_quantity_fixed6',
                detail: 'reportedQuantityFixed6 must match numeric(18,6).',
            );
        }

        $now = $this->clock !== null ? ($this->clock)() : new DateTimeImmutable('now', new DateTimeZone('UTC'));
        $progress = new WorkOrderProgress(
            id: UuidV7::generate(),
            accountId: $ctx->accountId->value,
            companyId: $companyId,
            siteId: $workOrder->siteId,
            workOrderId: $workOrder->id,
            estimateItemId: $matchedItem->id,
            reportedDate: new DateTimeImmutable($input->reportedDate, new DateTimeZone('UTC')),
            reportedQuantityFixed6: $input->reportedQuantityFixed6,
            acceptedQuantityFixed6: null,
            acceptanceStatus: 'submitted',
            evidenceFileIds: $input->evidenceFileIds,
            submittedBy: $ctx->actorUserId->value,
            reviewedBy: null,
            reviewedAt: null,
            reviewComment: null,
            includedInKs2Id: null,
            createdAt: $now,
        );

        $this->workOrders->saveProgress($progress);
        if ($workOrder->status === 'issued') {
            $this->workOrders->save($workOrder->withStatus('in_progress', $now));
        }

        return new SubmitWorkOrderProgressOutput(
            progressId: $progress->id,
            workOrderId: $workOrder->id,
            acceptanceStatus: $progress->acceptanceStatus,
            reportedQuantityFixed6: $progress->reportedQuantityFixed6,
        );
    }
}
