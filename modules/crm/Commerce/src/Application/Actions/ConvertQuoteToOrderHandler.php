<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Commerce\Application\Actions;

use DateTimeImmutable;
use FlexCrm\Modules\Commerce\Infrastructure\CommercePersistenceErrorMapper;
use FlexCrm\Modules\Commerce\Contracts\FxSnapshotStore;
use FlexCrm\Modules\Commerce\Contracts\QuoteDealSync;
use FlexCrm\Modules\Commerce\Contracts\CommerceGateway;
use FlexCrm\Modules\Commerce\Domain\FxSnapshotPolicy;
use FlexCrm\Modules\Commerce\Domain\StoreScopeGuard;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexCrm\Modules\Commerce\Domain\Problems\CommerceProblems;

final readonly class ConvertQuoteToOrderHandler
{
    public function __construct(
        private CommerceGateway $commerce,
        private StoreScopeGuard $scope,
        private QuoteDealSync $deals,
        private FxSnapshotStore $snapshots,
        private FxSnapshotPolicy $fx,
        private SyncQuoteToDealHandler $sync,
    ) {}

    public function execute(array $store, string $id, ?string $ifMatch = null): array
    {
        if ($ifMatch !== null) {
            $token = trim($ifMatch, "\" \t");
            if ($token !== '' && strtolower($token) !== strtolower($id)) {
                throw CommerceProblems::fromCode('precondition_failed', 412);
            }
        }

        $this->scope->requireRecord($store, 'negotiated_quote', $id);
        $this->commerce->lockConversion($store, $id);
        $quote = $this->scope->requireRecord($store, 'negotiated_quote', $id, lock: true);
        $deal = $this->commerce->linkedDeal($store, 'negotiated_quote', $id) ?? throw CommerceProblems::missing();
        if ($quote['status'] === 'converted') {
            $order = $this->scope->requireRecord($store, 'orders', substr($quote['converted_order_ref'], strlen('order:')));
            if (($this->snapshots->find($store, $order['id'])['quote_id'] ?? null) !== $id) {
                throw CommerceProblems::conflict();
            }

            return $order;
        }

        if (($quote['valid_until'] ?? null) !== null && new DateTimeImmutable((string) $quote['valid_until']) <= new DateTimeImmutable('now')) {
            throw CommerceProblems::fromCode('quote_expired', 409);
        }

        $terms = $this->deals->fxTerms($store, $deal);
        if ($terms['status'] !== 'open' || $terms['commerz_order_id'] !== null) {
            throw CommerceProblems::conflict();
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
