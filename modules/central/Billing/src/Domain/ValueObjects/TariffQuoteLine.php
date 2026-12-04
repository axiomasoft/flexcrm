<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Billing\Domain\ValueObjects;

use Brick\Math\BigInteger;
use Brick\Math\BigRational;
use InvalidArgumentException;

/**
 * Single priced line inside a `TariffQuoteBreakdown` (`ADR-N22`, `S05` §5.1).
 *
 * Guarantees `gross === net + vat`, marks proration lines `discountable = false`
 * (preventing double promo application in `Commerz\Promotions`), and preserves
 * seller / partner revenue-share metadata for `MultiSellerOrderSplitterService`.
 */
final readonly class TariffQuoteLine
{
    public const string KIND_CYCLE = 'cycle';
    public const string KIND_PRORATION_CREDIT = 'proration_credit';
    public const string KIND_PRORATION_DEBIT = 'proration_debit';
    public const string KIND_USAGE_PACK = 'usage_pack';

    public const string RECOGNITION_RATABLE = 'ratable_over_period';
    public const string RECOGNITION_UPON_CONSUMPTION = 'upon_consumption';

    public function __construct(
        public string $lineKey,
        public string $slotKey,
        public string $lineKind,
        public int $quantity,
        public BigInteger $monthlyBaseMinor,
        public BigRational $cyclePriceMinor,
        public BigRational $exactNetMinor,
        public MoneyAmount $net,
        public MoneyAmount $vat,
        public MoneyAmount $gross,
        public TaxRegime $taxRegime,
        public string $taxCategory,
        public string $revenueRecognition,
        public bool $discountable,
        public string $sellerRef = 'flexcrm',
        public string $trustTier = 'first_party_core',
        public int $revenueShareBps = 0,
    ) {
        if ($this->lineKey === '' || $this->slotKey === '') {
            throw new InvalidArgumentException('TariffQuoteLine requires non-empty lineKey and slotKey.');
        }
        if ($this->quantity < 0) {
            throw new InvalidArgumentException('TariffQuoteLine quantity cannot be negative.');
        }
        if ($this->revenueShareBps < 0 || $this->revenueShareBps > 10000) {
            throw new InvalidArgumentException('Revenue share basis points must be between 0 and 10000.');
        }
        if (!$this->net->plus($this->vat)->equals($this->gross)) {
            throw new InvalidArgumentException(sprintf(
                'Accounting invariant violated on line "%s": net (%s) + vat (%s) !== gross (%s).',
                $this->lineKey,
                $this->net->minor->__toString(),
                $this->vat->minor->__toString(),
                $this->gross->minor->__toString(),
            ));
        }
    }

    /**
     * Canonical RFC 8785 JCS-ready representation (strings/ints/bools only, zero floats).
     *
     * @return array<string, string|int|bool>
     */
    public function toCanonicalArray(): array
    {
        return [
            'discountable' => $this->discountable,
            'exact_net_rational' => $this->exactNetMinor->simplified()->__toString(),
            'gross_minor' => $this->gross->toInt(),
            'line_key' => $this->lineKey,
            'line_kind' => $this->lineKind,
            'monthly_base_minor' => $this->monthlyBaseMinor->toInt(),
            'net_minor' => $this->net->toInt(),
            'quantity' => $this->quantity,
            'revenue_recognition' => $this->revenueRecognition,
            'revenue_share_bps' => $this->revenueShareBps,
            'seller_ref' => $this->sellerRef,
            'slot_key' => $this->slotKey,
            'tax_category' => $this->taxCategory,
            'tax_regime' => $this->taxRegime->value,
            'trust_tier' => $this->trustTier,
            'vat_minor' => $this->vat->toInt(),
            'vat_rate_percent' => $this->taxRegime->vatRatePercent(),
        ];
    }
}
