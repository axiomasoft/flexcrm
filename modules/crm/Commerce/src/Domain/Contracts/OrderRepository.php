<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Commerce\Domain\Contracts;

use FlexCrm\Modules\Commerce\Domain\Entities\ClientSubscription;
use FlexCrm\Modules\Commerce\Domain\Entities\CommercialInvoice;
use FlexCrm\Modules\Commerce\Domain\Entities\CommercialOrder;

/**
 * Persistence contract for commercial orders, invoices, and subscriptions (`commerce.*`).
 */
interface OrderRepository
{
    public function findById(string $companyId, string $orderId): ?CommercialOrder;

    public function findByDealId(string $companyId, string $dealId): ?CommercialOrder;

    public function findByQuoteId(string $companyId, string $quoteId): ?CommercialOrder;

    /**
     * @return list<CommercialOrder>
     */
    public function listByCompany(
        string $companyId,
        ?string $status = null,
        ?string $dealId = null,
        int $limit = 50,
        ?string $after = null,
    ): array;

    public function saveOrder(CommercialOrder $order): CommercialOrder;

    public function findInvoiceById(string $companyId, string $invoiceId): ?CommercialInvoice;

    public function findInvoiceByOrderId(string $companyId, string $orderId): ?CommercialInvoice;

    public function saveInvoice(CommercialInvoice $invoice): CommercialInvoice;

    public function findSubscriptionById(string $companyId, string $subscriptionId): ?ClientSubscription;

    public function saveSubscriptionWithVersion(ClientSubscription $subscription, int $expectedVersion): ClientSubscription;
}
