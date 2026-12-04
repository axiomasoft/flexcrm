<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Commerce\Domain\Contracts;

use FlexCrm\Modules\Commerce\Domain\Entities\QuoteLineItem;

/**
 * ACL Contract 4/5 isolating `axiomasoft/commerz` order placement and billing documents.
 */
interface CommerzOrderBillingGateway
{
    /**
     * @param  list<QuoteLineItem>  $lines
     * @return array{
     *     commerz_order_ref: string,
     *     order_number: string,
     *     status: string,
     * }
     */
    public function createAndPlaceOrder(
        string $companyId,
        ?string $quoteId,
        array $lines,
        string $currency,
        string $shipmentTaxDate,
        ?string $dealId = null,
        ?string $idempotencyKey = null,
    ): array;

    /**
     * @return array{
     *     commerz_invoice_ref: string,
     *     invoice_number: string,
     *     status: string,
     * }
     */
    public function issueInvoiceForOrder(
        string $companyId,
        string $orderId,
        string $shipmentTaxDate,
    ): array;

    /**
     * @return list<array{
     *     order_id: string,
     *     order_number: string,
     *     status: string,
     *     shipment_tax_date: string,
     *     currency: string,
     *     total_net_minor: int,
     *     total_vat_minor: int,
     *     total_gross_minor: int,
     * }>
     */
    public function listOrders(
        string $companyId,
        ?string $status = null,
        ?string $dealId = null,
        int $limit = 50,
        ?string $after = null,
    ): array;
}
