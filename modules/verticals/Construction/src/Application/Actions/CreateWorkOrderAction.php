<?php

declare(strict_types=1);

namespace FlexCrm\Verticals\Construction\Application\Actions;

use Closure;
use DateTimeImmutable;
use DateTimeZone;
use FlexChassis\Kernel\Identifiers\UuidV7;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Problem\ProblemCategory;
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
use FlexCrm\Verticals\Construction\Domain\Contracts\EstimateRepository;
use FlexCrm\Verticals\Construction\Domain\Contracts\SiteRepository;
use FlexCrm\Verticals\Construction\Domain\Contracts\WorkOrderRepository;
use FlexCrm\Verticals\Construction\Domain\Entities\WorkOrder;

final readonly class CreateWorkOrderInput
{
    public function __construct(
        public string $siteId,
        public string $estimateId,
        public string $orderNumber,
        public string $title,
        public string $assigneeUserId,
        public string $supervisorUserId,
        public string $plannedStartDate,
        public string $plannedEndDate,
        public int $plannedAmountMinor = 0,
        public ?string $contractorCompanyId = null,
    ) {}
}

final readonly class CreateWorkOrderOutput
{
    public function __construct(
        public string $workOrderId,
        public string $orderNumber,
        public string $status,
        public int $plannedAmountMinor,
    ) {}
}

#[Operation(
    id: 'construction.work_orders.create',
    mutation: true,
    idempotency: IdempotencyPolicy::REQUIRED_JCS_24H,
    hitl: HitlPolicy::OPTIONAL_ELICITATION,
    transactional: true,
    defaultTimeoutMs: 5000,
    summary: 'Issue a work order against a construction site and approved estimate.',
)]
#[ExposeRest(method: HttpMethod::POST, path: '/api/v1/apps/construction/work-orders', successStatus: 201)]
#[ExposeWire(path: '/internal/v1/construction/work-orders/create', allowedCallers: ['crm', 'ai'], mutation: true)]
#[ExposeMcp(
    name: 'construction_create_work_order',
    description: 'Issue a construction work order for an internal foreman or assigned external subcontractor (confirm_on_write).',
    readOnlyHint: false,
    destructiveHint: false,
    idempotentHint: true,
)]
#[RequiresEntitlement(appSlot: 'app:construction', requiresUserSeat: true)]
#[RequiresPermission(permissionKey: 'construction.work_orders.create')]
final readonly class CreateWorkOrderAction
{
    /**
     * @param ?Closure(): DateTimeImmutable $clock
     */
    public function __construct(
        private SiteRepository $sites,
        private EstimateRepository $estimates,
        private WorkOrderRepository $workOrders,
        private ?Closure $clock = null,
    ) {}

    #[\NoDiscard]
    public function execute(CreateWorkOrderInput $input, OperationContext $ctx): CreateWorkOrderOutput
    {
        if (! $ctx->hasLicensedAppSlot('app:construction')) {
            throw new DomainProblem(
                category: ProblemCategory::EntitlementRequired,
                errorCode: 'entitlements.app_seat_required',
                detail: 'Creating work orders requires an active personal app:construction seat.',
                httpStatusOverride: 403,
            );
        }

        $companyId = $ctx->activeCompanyId?->value ?? throw new DomainProblem(
            category: ProblemCategory::Authorization,
            errorCode: 'construction.active_company_required',
            detail: 'Active company context is required.',
        );

        $site = $this->sites->findById($ctx->accountId->value, $companyId, $input->siteId);
        if ($site === null) {
            throw new DomainProblem(
                category: ProblemCategory::NotFound,
                errorCode: 'construction.site_not_found',
                detail: sprintf('Construction site "%s" was not found.', $input->siteId),
            );
        }

        $estimate = $this->estimates->findById($ctx->accountId->value, $companyId, $input->estimateId);
        if ($estimate === null || $estimate->siteId !== $site->id) {
            throw new DomainProblem(
                category: ProblemCategory::NotFound,
                errorCode: 'construction.estimate_not_found',
                detail: sprintf('Estimate "%s" was not found on site "%s".', $input->estimateId, $site->id),
            );
        }

        $startDate = new DateTimeImmutable($input->plannedStartDate, new DateTimeZone('UTC'));
        $endDate = new DateTimeImmutable($input->plannedEndDate, new DateTimeZone('UTC'));
        if ($endDate < $startDate) {
            throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'construction.invalid_work_order_dates',
                detail: 'plannedEndDate must not precede plannedStartDate.',
            );
        }

        if ($input->plannedAmountMinor < 0) {
            throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'construction.negative_planned_amount',
                detail: 'plannedAmountMinor cannot be negative.',
            );
        }

        $now = $this->clock !== null ? ($this->clock)() : new DateTimeImmutable('now', new DateTimeZone('UTC'));
        $workOrder = new WorkOrder(
            id: UuidV7::generate(),
            accountId: $ctx->accountId->value,
            companyId: $companyId,
            siteId: $site->id,
            estimateId: $estimate->id,
            orderNumber: trim($input->orderNumber),
            title: trim($input->title),
            status: 'issued',
            contractorCompanyId: $input->contractorCompanyId,
            assigneeUserId: $input->assigneeUserId,
            supervisorUserId: $input->supervisorUserId,
            plannedStartDate: $startDate,
            plannedEndDate: $endDate,
            plannedAmountMinor: $input->plannedAmountMinor,
            createdAt: $now,
            updatedAt: $now,
        );

        $this->workOrders->save($workOrder);

        return new CreateWorkOrderOutput(
            workOrderId: $workOrder->id,
            orderNumber: $workOrder->orderNumber,
            status: $workOrder->status,
            plannedAmountMinor: $workOrder->plannedAmountMinor,
        );
    }
}
