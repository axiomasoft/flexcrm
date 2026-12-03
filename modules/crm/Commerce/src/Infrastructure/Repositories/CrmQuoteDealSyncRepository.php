<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Commerce\Infrastructure\Repositories;

use FlexCrm\Modules\Commerce\Infrastructure\CommercePersistenceErrorMapper;
use Brick\Math\BigInteger;
use Brick\Math\RoundingMode;
use FlexChassis\Kernel\Database\ScopedDatabasePort;
use FlexChassis\Kernel\Money\ZeroFloatAssertion;
use FlexCrm\Modules\Sales\Contracts\QuoteSnapshotStore;
use FlexCrm\Modules\Sales\Contracts\QuoteSync;
use FlexCrm\Modules\Commerce\Contracts\QuoteDealSync;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexCrm\Modules\Commerce\Domain\Problems\CommerceProblems;

final readonly class CrmQuoteDealSyncRepository implements QuoteDealSync
{
    /** @param class-string $quoteSnapshotClass DTO named by the CRM quote ports. */
    public function __construct(
        private ScopedDatabasePort $database,
        private QuoteSnapshotStore $snapshots,
        private QuoteSync $deals,
        private string $quoteSnapshotClass,
    ) {}

    public function sync(array $store, string $dealId, array $quote): void
    {
        $items = array_map(self::line(...), json_decode($quote['locked_lines'], true, flags: JSON_THROW_ON_ERROR));
        $totalMinor = ZeroFloatAssertion::parseMinorUnitsInt($quote['total_minor']);
        $snapshot = new ($this->quoteSnapshotClass)(
            $quote['id'], 'negotiated_quote', $quote['status'], $quote['revision'], $quote['currency'], $totalMinor, $items,
            validUntil: $quote['valid_until'],
        );
        $this->snapshots->publish($dealId, $snapshot);
        $this->deals->attachSyncedQuoteItems($dealId, $snapshot);
    }

    public function linkOrder(array $store, string $dealId, string $quoteId, string $orderId): void
    {
        $this->deals->linkOrder($dealId, $quoteId, $orderId);
    }

    public function fxTerms(array $store, string $dealId): array
    {
        $db = $this->database->connection();
        // CRM's current QuoteSyncPort accepts an existing quote snapshot but exposes no FX read DTO.
        $row = $db->table('crm.crm_deals')->useWritePdo()
            ->where(['company_id' => $store['company_id'], 'id' => $dealId])->whereNull('archived_at')
            ->lock('FOR UPDATE NOWAIT')->first([
                'id', 'currency', 'base_currency', 'fx_rate', 'status', 'commerz_order_id',
                $db->raw("CASE WHEN currency = base_currency THEN 'identity' ELSE fx_rate_source END AS fx_source"),
                $db->raw("((COALESCE(fx_rate_as_of, CASE WHEN currency = base_currency THEN created_at END)) AT TIME ZONE 'UTC')::date AS fx_rate_date"),
            ]);
        if ($row === null) {
            throw CommerceProblems::missing();
        }

        return (array) $row;
    }

    private static function line(array $line): array
    {
        $quantity = (int) $line['quantity'];
        $price = ZeroFloatAssertion::parseMinorUnitsInt($line['unit_price_minor']);
        $amount = ZeroFloatAssertion::parseMinorUnitsInt($line['total_minor']);
        $tax = ZeroFloatAssertion::parseMinorUnitsInt($line['tax_total_minor']);
        $gross = BigInteger::of($price)->multipliedBy($quantity);
        $included = $line['tax_included'] === true;
        $taxable = $included ? $amount : $amount - $tax;
        $discount = $gross->minus($taxable)->toInt();
        if ($discount < 0 || $taxable < 0) {
            throw CommerceProblems::conflict();
        }
        $code = 'no_vat';
        if ($tax !== 0) {
            foreach ([22, 10, 7, 5] as $rate) {
                if (BigInteger::of($taxable)->multipliedBy($rate)
                    ->dividedBy($included ? 100 + $rate : 100, RoundingMode::HalfUp)->isEqualTo($tax)) {
                    $code = 'vat_'.$rate;
                    break;
                }
            }
            if ($code === 'no_vat') {
                throw CommerceProblems::conflict();
            }
        }

        return [
            'quote_line_key' => $line['line_id'],
            'product_ref' => $line['sellable']['ref'],
            'name' => $line['sellable']['name'],
            'sku' => $line['sellable']['sku'],
            'quantity' => $quantity,
            'unit_price_minor' => $price,
            'discount_type' => $discount === 0 ? 'none' : 'fixed',
            'discount_minor' => $discount,
            'tax_mode' => $tax === 0 ? 'none' : ($included ? 'included' : 'excluded'),
            'tax_rate_code' => $code,
        ];
    }
}
