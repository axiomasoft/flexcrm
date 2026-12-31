<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Commerce\Application\Queries;

use FlexCMS\Kernel\Problem\DomainProblem;
use FlexCMS\Kernel\Problem\ProblemCategory;
use FlexCrm\Modules\Commerce\Domain\Contracts\CommerzStockGateway;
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

final readonly class CheckWarehouseStockInput
{
    public function __construct(
        #[FromQuery]
        public string $variantId,
        #[FromQuery]
        public ?string $warehouseId = null,
    ) {}
}

final readonly class CheckWarehouseStockOutput
{
    public function __construct(
        public string $variantId,
        public ?string $warehouseId,
        public string $availableQtyFixed6,
        public string $reservedQtyFixed6,
        public bool $inStock,
    ) {}
}

#[Operation(
    id: 'commerce.stock.check',
    mutation: false,
    idempotency: IdempotencyPolicy::NONE,
    hitl: HitlPolicy::NONE,
    transactional: true,
    defaultTimeoutMs: 3000,
    summary: 'Check available and reserved warehouse stock via CommerzStockGateway.',
)]
#[ExposeRest(method: HttpMethod::GET, path: '/api/v1/commerce/stock')]
#[ExposeWire(path: '/internal/v1/commerce/stock/check', allowedCallers: ['crm', 'ai'], mutation: false)]
#[ExposeMcp(
    name: 'commerce_check_stock',
    description: 'Check sellable variant stock availability across warehouses.',
    readOnlyHint: true,
    destructiveHint: false,
    idempotentHint: true,
)]
#[RequiresPermission(permissionKey: 'commerce.stock.view', resourceParam: 'variantId')]
#[RequiresEntitlement(featureKey: 'commerce.core.enabled', appSlot: 'app:commerce', requiresUserSeat: true)]
final readonly class CheckWarehouseStockQuery
{
    public function __construct(
        private CommerzStockGateway $stock,
    ) {}

    #[\NoDiscard]
    public function execute(CheckWarehouseStockInput $input, OperationContext $ctx): CheckWarehouseStockOutput
    {
        $companyId = $ctx->activeScopeId?->value ?? throw new DomainProblem(
            category: ProblemCategory::Authorization,
            errorCode: 'commerce.active_company_required',
            detail: 'Checking warehouse stock requires an active company scope.',
        );

        $res = $this->stock->checkAvailability(
            companyId: $companyId,
            variantId: $input->variantId,
            warehouseId: $input->warehouseId,
        );

        return new CheckWarehouseStockOutput(
            variantId: $res['variant_id'],
            warehouseId: $res['warehouse_id'],
            availableQtyFixed6: $res['available_qty_fixed6'],
            reservedQtyFixed6: $res['reserved_qty_fixed6'],
            inStock: $res['in_stock'],
        );
    }
}
