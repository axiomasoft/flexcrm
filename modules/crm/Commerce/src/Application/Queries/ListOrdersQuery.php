<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Commerce\Application\Queries;

use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Problem\ProblemCategory;
use FlexCrm\Modules\Commerce\Domain\Contracts\OrderRepository;
use FlexCrm\Modules\Commerce\Domain\Entities\CommercialOrder;
use FlexCrm\Sdk\Attributes\ExposeMcp;
use FlexCrm\Sdk\Attributes\ExposeRest;
use FlexCrm\Sdk\Attributes\ExposeWire;
use FlexCrm\Sdk\Attributes\FromQuery;
use FlexCrm\Sdk\Attributes\HitlPolicy;
use FlexCrm\Sdk\Attributes\HttpMethod;
use FlexCrm\Sdk\Attributes\IdempotencyPolicy;
use FlexCrm\Sdk\Attributes\Operation;
use FlexCrm\Sdk\Attributes\RequiresEntitlement;
use FlexCrm\Sdk\Attributes\RequiresPermission;
use FlexCrm\Sdk\Operations\OperationContext;

final readonly class ListOrdersInput
{
    public function __construct(
        #[FromQuery]
        public ?string $status = null,
        #[FromQuery]
        public ?string $dealId = null,
        #[FromQuery]
        public int $limit = 50,
        #[FromQuery]
        public ?string $after = null,
    ) {}
}

final readonly class OrderSummaryOutput
{
    public function __construct(
        public string $orderId,
        public ?string $dealId,
        public ?string $quoteId,
        public string $orderNumber,
        public string $status,
        public string $shipmentTaxDate,
        public string $currency,
        public int $totalNetMinor,
        public int $totalVatMinor,
        public int $totalGrossMinor,
    ) {}
}

final readonly class ListOrdersOutput
{
    /**
     * @param  list<OrderSummaryOutput>  $orders
     */
    public function __construct(
        public array $orders,
        public ?string $nextCursor = null,
    ) {}
}

#[Operation(
    id: 'commerce.orders.list',
    mutation: false,
    idempotency: IdempotencyPolicy::NONE,
    hitl: HitlPolicy::NONE,
    transactional: true,
    defaultTimeoutMs: 3000,
    summary: 'List commercial orders scoped to the active company.',
)]
#[ExposeRest(method: HttpMethod::GET, path: '/api/v1/commerce/orders')]
#[ExposeWire(path: '/internal/v1/commerce/orders/list', allowedCallers: ['crm', 'ai'], mutation: false)]
#[ExposeMcp(
    name: 'commerce_list_orders',
    description: 'List commercial orders with status, shipment_tax_date, and exact minor totals.',
    readOnlyHint: true,
    destructiveHint: false,
    idempotentHint: true,
)]
#[RequiresPermission(permissionKey: 'commerce.order.view')]
#[RequiresEntitlement(featureKey: 'commerce.core.enabled', appSlot: 'app:commerce', requiresUserSeat: true)]
final readonly class ListOrdersQuery
{
    public function __construct(
        private OrderRepository $orders,
    ) {}

    #[\NoDiscard]
    public function execute(ListOrdersInput $input, OperationContext $ctx): ListOrdersOutput
    {
        $companyId = $ctx->activeCompanyId?->value ?? throw new DomainProblem(
            category: ProblemCategory::Authorization,
            errorCode: 'commerce.active_company_required',
            detail: 'Listing commercial orders requires an active company scope.',
        );

        $limit = max(1, min(100, $input->limit));
        $rows = $this->orders->listByCompany(
            companyId: $companyId,
            status: $input->status,
            dealId: $input->dealId,
            limit: $limit,
            after: $input->after,
        );

        $items = array_map(
            static fn (CommercialOrder $order): OrderSummaryOutput => new OrderSummaryOutput(
                orderId: $order->id,
                dealId: $order->dealId,
                quoteId: $order->quoteId,
                orderNumber: $order->orderNumber,
                status: $order->status,
                shipmentTaxDate: $order->shipmentTaxDate,
                currency: $order->currency,
                totalNetMinor: $order->totals->netMinor,
                totalVatMinor: $order->totals->vatMinor,
                totalGrossMinor: $order->totals->grossMinor,
            ),
            $rows,
        );

        $nextCursor = count($items) === $limit ? $items[count($items) - 1]->orderId : null;

        return new ListOrdersOutput(
            orders: $items,
            nextCursor: $nextCursor,
        );
    }
}
