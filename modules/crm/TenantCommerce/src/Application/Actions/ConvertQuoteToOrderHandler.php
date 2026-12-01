<?php

declare(strict_types=1);

namespace FlexCrm\Modules\TenantCommerce\Application\Actions;

use FlexCrm\Modules\TenantCommerce\Contracts\FxSnapshotPort;
use FlexCrm\Modules\TenantCommerce\Contracts\QuoteDealSyncPort;
use FlexCrm\Modules\TenantCommerce\Contracts\TenantCommercePort;
use FlexCrm\Modules\TenantCommerce\Domain\FxSnapshotPolicy;
use FlexCrm\Modules\TenantCommerce\Domain\StoreScopeGuard;
use FlexCrm\Modules\TenantCommerce\Domain\TenantCommerceException;

final readonly class ConvertQuoteToOrderHandler
{
    public function __construct(
        private TenantCommercePort $commerce,
        private StoreScopeGuard $scope,
        private QuoteDealSyncPort $deals,
        private FxSnapshotPort $snapshots,
        private FxSnapshotPolicy $fx,
        private SyncQuoteToDealHandler $sync,
    ) {}

    public function execute(array $store, string $id): array
    {
        $this->scope->requireRecord($store, 'negotiated_quote', $id);
        $this->commerce->lockConversion($store, $id);
        $quote = $this->scope->requireRecord($store, 'negotiated_quote', $id, lock: true);
        $deal = $this->commerce->linkedDeal($store, 'negotiated_quote', $id) ?? throw TenantCommerceException::missing();
        if ($quote['status'] === 'converted') {
            $order = $this->scope->requireRecord($store, 'orders', substr($quote['converted_order_ref'], strlen('order:')));
            if (($this->snapshots->find($store, $order['id'])['quote_id'] ?? null) !== $id) {
                throw TenantCommerceException::conflict();
            }

            return $order;
        }

        $terms = $this->deals->fxTerms($store, $deal);
        if ($terms['status'] !== 'open' || $terms['commerz_order_id'] !== null) {
            throw TenantCommerceException::conflict();
        }
        $fx = $this->fx->capture($terms, $quote['currency'], (int) $quote['total_minor']);
        $order = $this->commerce->changeQuote($store, 'convert', $quote, []);
        $quote['status'] = 'converted';
        $this->sync->execute($store, $quote, $deal, $order['id']);
        $this->snapshots->finalize($store, $order, $id, $fx);
        $this->commerce->linkQuote($store, 'negotiated_quote', $id, $deal, primary: true);
        $this->commerce->publish('commerce.quote.converted', 'quote', $id, 2, [
            'order_id' => $order['id'], 'deal_id' => $deal,
        ]);
        $this->commerce->publish('commerce.order.placed', 'order', $order['id'], 1, [
            'quote_id' => $id, 'deal_id' => $deal, 'currency' => $order['currency'], 'total_minor' => (string) $order['total_minor'],
        ]);

        return $order;
    }
}
