<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Sales\Application\Deal\Services;

use FlexCrm\Modules\Sales\Application\Deal\Ports\DealItemsRepository;
use FlexCrm\Modules\Sales\Application\Stage\Ports\SalesEventPublisher;
use FlexCrm\Modules\Sales\Application\Stage\Ports\SalesRecordRepository;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexCrm\Modules\Sales\Domain\Problems\SalesProblems;
use FlexCrm\Modules\Sales\Contracts\DealTotalsDto;
use FlexCrm\Modules\Sales\Contracts\QuoteSync;
use FlexCrm\Modules\Sales\Domain\Deal\SyncedQuote;
use FlexCrm\Modules\Sales\Domain\Money\DealTotalsCalculator;
use FlexCrm\Modules\Sales\Domain\Stage\SalesEntity;

final readonly class SyncDealQuoteService implements QuoteSync
{
    public function __construct(
        private SalesRecordRepository $records,
        private DealItemsRepository $items,
        private DealTotalsCalculator $calculator,
        private SalesEventPublisher $events,
    ) {}

    public function attachSyncedQuoteItems(string $dealId, SyncedQuote $quote): DealTotalsDto
    {
        $deal = $this->records->find(SalesEntity::Deal, $dealId, lock: true);
        $previous = $this->items->syncedQuote($dealId);
        if ($previous !== null && ($previous['commerz_quote_id'] !== $quote->id || $previous['quote_kind'] !== $quote->kind)) {
            throw SalesProblems::fromCode('deal_quote_already_synced', 409, 'Another quote already drives this deal.');
        }
        $totals = $this->calculator->calculate($quote->currency, $quote->items, $quote->discountType, $quote->discountBps, $quote->discountMinor);
        if ($totals->amountMinor !== $quote->totalMinor || $totals->currency !== $deal['currency']) {
            throw SalesProblems::fromCode('quote_totals_mismatch', 409, 'Quote totals or currency do not match the deal.');
        }
        $keys = array_column($totals->lines, 'quote_line_key');
        if (in_array(null, $keys, true) || in_array('', $keys, true) || count(array_unique($keys)) !== count($keys)) {
            throw SalesProblems::invalidInput();
        }
        $base = $this->calculator->convertCurrency($totals->amountMinor, $deal['currency'], $deal['base_currency'], (string) $deal['fx_rate']);
        if ($previous !== null && (int) $previous['quote_version'] === $quote->version) {
            if ((int) $previous['total_minor'] !== $quote->totalMinor || $previous['quote_status'] !== $quote->status
                || !$this->items->matches($dealId, $totals, $quote->discountType, $quote->discountBps)) {
                throw SalesProblems::fromCode('quote_version_conflict', 409, 'The quote version has already been synced with different data.');
            }

            return $totals;
        }
        if ($previous !== null && (int) $previous['quote_version'] > $quote->version) {
            throw SalesProblems::fromCode('stale_quote_version', 409, 'A newer quote version is already synced.');
        }
        if ($deal['status'] !== 'open' || $deal['commerz_order_id'] !== null) {
            throw SalesProblems::fromCode('deal_financials_locked', 409, 'Closed or ordered deals have locked financials.');
        }
        $this->items->syncQuote($dealId, $quote);
        $this->items->replace($dealId, $totals, $quote->discountType, $quote->discountBps, $base, $quote->id);
        $this->events->publish('crm.deal.updated', 'deal', $dealId, (int) $deal['version'] + 1,
            ['amount_mode' => 'synced_quote', 'primary_quote_id' => $quote->id]);

        return $totals;
    }

    public function linkOrder(string $dealId, string $quoteId, string $orderId): void
    {
        $deal = $this->records->find(SalesEntity::Deal, $dealId, lock: true);
        if ($deal['amount_mode'] !== 'synced_quote' || $deal['primary_quote_id'] !== $quoteId || $deal['status'] === 'lost'
            || ($deal['commerz_order_id'] !== null && $deal['commerz_order_id'] !== $orderId)) {
            throw SalesProblems::fromCode('deal_order_conflict', 409, 'The order cannot be attached to this deal.');
        }
        if ($deal['commerz_order_id'] === null) {
            $this->items->linkOrder($dealId, $orderId);
            $this->events->publish('crm.deal.updated', 'deal', $dealId, (int) $deal['version'] + 1, ['commerz_order_id' => $orderId]);
        }
    }
}
