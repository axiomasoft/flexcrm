<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Commerce\Domain\Contracts;

/**
 * ACL Contract 3/5 isolating `axiomasoft/commerz` warehouse stock availability and reservations.
 */
interface CommerzStockGateway
{
    /**
     * @return array{
     *     variant_id: string,
     *     warehouse_id: ?string,
     *     available_qty_fixed6: string,
     *     reserved_qty_fixed6: string,
     *     in_stock: bool,
     * }
     */
    public function checkAvailability(
        string $companyId,
        string $variantId,
        ?string $warehouseId = null,
    ): array;

    /**
     * @param  list<array{variant_id: string, qty_fixed6: string}>  $items
     * @return array{reservation_ref: string, reserved: bool}
     */
    public function reserveStock(string $companyId, string $orderId, array $items): array;
}
