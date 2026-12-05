<?php

declare(strict_types=1);

namespace FlexCrm\Verticals\Construction\Application\Queries;

use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Problem\ProblemCategory;
use FlexCrm\Sdk\Attributes\ExposeMcp;
use FlexCrm\Sdk\Attributes\ExposeRest;
use FlexCrm\Sdk\Attributes\FromQuery;
use FlexCrm\Sdk\Attributes\FromRoute;
use FlexCrm\Sdk\Attributes\HitlPolicy;
use FlexCrm\Sdk\Attributes\HttpMethod;
use FlexCrm\Sdk\Attributes\IdempotencyPolicy;
use FlexCrm\Sdk\Attributes\Operation;
use FlexCrm\Sdk\Attributes\RequiresEntitlement;
use FlexCrm\Sdk\Attributes\RequiresPermission;
use FlexCrm\Sdk\Operations\OperationContext;
use FlexCrm\Verticals\Construction\Domain\Contracts\SiteContractorRepository;
use FlexCrm\Verticals\Construction\Domain\Contracts\SiteRepository;
use FlexCrm\Verticals\Construction\Domain\Contracts\WorkOrderRepository;

final readonly class ListWorkOrdersInput
{
    public function __construct(
        #[FromRoute('id')]
        public string $siteId,
        #[FromQuery('status')]
        public ?string $status = null,
    ) {}
}

final readonly class ListWorkOrdersOutput
{
    /**
     * @param list<array<string, string|int>> $workOrders
     */
    public function __construct(
        public array $workOrders,
        public int $totalCount,
    ) {}
}

#[Operation(
    id: 'construction.work_orders.list',
    mutation: false,
    idempotency: IdempotencyPolicy::NONE,
    hitl: HitlPolicy::NONE,
    transactional: true,
    defaultTimeoutMs: 4000,
    summary: 'List work orders for a construction site (scoped for external contractors).',
)]
#[ExposeRest(method: HttpMethod::GET, path: '/api/v1/apps/construction/sites/{id}/work-orders', successStatus: 200)]
#[ExposeMcp(
    name: 'construction_list_work_orders',
    description: 'List work orders for a construction site respecting external contractor assignment scope.',
    readOnlyHint: true,
    idempotentHint: true,
)]
#[RequiresEntitlement(appSlot: 'app:construction', requiresUserSeat: true)]
#[RequiresEntitlement(appSlot: 'app:construction_external', requiresUserSeat: true)]
#[RequiresPermission(permissionKey: 'construction.work_orders.view', resourceParam: 'siteId', entityType: 'construction.site')]
final readonly class ListWorkOrdersQuery
{
    public function __construct(
        private SiteRepository $sites,
        private WorkOrderRepository $workOrders,
        private SiteContractorRepository $contractors,
    ) {}

    #[\NoDiscard]
    public function execute(ListWorkOrdersInput $input, OperationContext $ctx): ListWorkOrdersOutput
    {
        $hasInternal = $ctx->hasLicensedAppSlot('app:construction');
        $hasExternal = $ctx->hasLicensedAppSlot('app:construction_external');

        if (! $hasInternal && ! $hasExternal) {
            throw new DomainProblem(
                category: ProblemCategory::EntitlementRequired,
                errorCode: 'entitlements.app_seat_required',
                detail: 'Listing work orders requires an app:construction or app:construction_external seat.',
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

        $isExternalOnly = ! $hasInternal && $hasExternal;
        if ($isExternalOnly) {
            $assignment = $this->contractors->findActiveAssignment($ctx->accountId->value, $companyId, $site->id, $ctx->actorUserId->value);
            if ($assignment === null || ! $assignment->allowsWbsPath($site->wbsPath)) {
                throw new DomainProblem(
                    category: ProblemCategory::Authorization,
                    errorCode: 'access.assigned_object_denied',
                    detail: 'External contractor is not assigned to this construction site.',
                    httpStatusOverride: 403,
                );
            }
        }

        $orders = $this->workOrders->listBySite($ctx->accountId->value, $companyId, $site->id, $input->status);
        $mapped = [];
        foreach ($orders as $order) {
            if ($isExternalOnly && $order->assigneeUserId !== $ctx->actorUserId->value) {
                continue;
            }
            $mapped[] = [
                'id' => $order->id,
                'order_number' => $order->orderNumber,
                'title' => $order->title,
                'status' => $order->status,
                'assignee_user_id' => $order->assigneeUserId,
                'planned_amount_minor' => $order->plannedAmountMinor,
            ];
        }

        return new ListWorkOrdersOutput(
            workOrders: $mapped,
            totalCount: count($mapped),
        );
    }
}
