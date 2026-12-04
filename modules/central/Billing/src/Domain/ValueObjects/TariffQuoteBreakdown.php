<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Billing\Domain\ValueObjects;

use Brick\Math\BigRational;
use DateTimeImmutable;
use InvalidArgumentException;

/**
 * Immutable priced quote breakdown produced by `HamiltonTariffPriceCalculator` (`ADR-N22`, `S05` §5.1).
 *
 * Enforces zero-kopek drift invariants across all lines:
 * - `sum(net_i) === totalNet`
 * - `sum(vat_i) === totalVat`
 * - `sum(gross_i) === totalGross === totalNet + totalVat`
 */
final readonly class TariffQuoteBreakdown
{
    public const string DOCUMENT_UPD_503 = 'upd_503';
    public const string DOCUMENT_UKD_502 = 'ukd_502';

    /** @var array<string, TariffQuoteLine> */
    public array $lines;

    public string $closingDocumentKind;

    /**
     * @param array<string, TariffQuoteLine> $lines
     */
    public function __construct(
        public ?string $quoteId,
        public string $accountId,
        public string $catalogVersionId,
        public ?string $baseRevisionId,
        public BillingCycle $billingCycle,
        public TaxRegime $sellerTaxRegime,
        public string $currency,
        public DateTimeImmutable $effectiveAt,
        public ?DateTimeImmutable $prorationAnchorAt,
        public ?BigRational $prorationFactor,
        array $lines,
        public MoneyAmount $subtotalNet,
        public MoneyAmount $discountMinor,
        public MoneyAmount $prorationNet,
        public MoneyAmount $totalNet,
        public MoneyAmount $totalVat,
        public MoneyAmount $totalGross,
        public string $quoteJcsHash,
        public ?DateTimeImmutable $expiresAt = null,
        public bool $previousInvoiceVoided = false,
    ) {
        if (preg_match('/\A[0-9a-f]{64}\z/', $this->quoteJcsHash) !== 1) {
            throw new InvalidArgumentException('quoteJcsHash must be a 64-char lowercase SHA-256 hex digest.');
        }

        $sorted = $lines;
        ksort($sorted, SORT_STRING);
        $this->lines = $sorted;

        $sumNet = MoneyAmount::zero($this->currency);
        $sumVat = MoneyAmount::zero($this->currency);
        $sumGross = MoneyAmount::zero($this->currency);

        foreach ($this->lines as $key => $line) {
            if ($line->lineKey !== $key) {
                throw new InvalidArgumentException(sprintf('Line key mismatch: map key "%s" !== lineKey "%s".', $key, $line->lineKey));
            }
            $sumNet = $sumNet->plus($line->net);
            $sumVat = $sumVat->plus($line->vat);
            $sumGross = $sumGross->plus($line->gross);
        }

        if (!$sumNet->equals($this->totalNet)) {
            throw new InvalidArgumentException('Zero-drift invariant violated: sum(net_i) !== totalNet.');
        }
        if (!$sumVat->equals($this->totalVat)) {
            throw new InvalidArgumentException('Zero-drift invariant violated: sum(vat_i) !== totalVat.');
        }
        if (!$sumGross->equals($this->totalGross) || !$this->totalNet->plus($this->totalVat)->equals($this->totalGross)) {
            throw new InvalidArgumentException('Zero-drift invariant violated: sum(gross_i) !== totalGross or totalNet + totalVat !== totalGross.');
        }

        $this->closingDocumentKind = $this->totalGross->isNegative()
            ? self::DOCUMENT_UKD_502
            : self::DOCUMENT_UPD_503;
    }

    public function line(string $lineKey): TariffQuoteLine
    {
        if (!isset($this->lines[$lineKey])) {
            throw new InvalidArgumentException(sprintf('Quote breakdown does not contain line "%s".', $lineKey));
        }

        return $this->lines[$lineKey];
    }

    public function requiresKktFiscalReceipt(string $buyerKind, string $paymentMethod): bool
    {
        if (!$this->totalGross->isPositive()) {
            return false;
        }
        if ($buyerKind === 'b2b' && $paymentMethod === 'bank_wire') {
            return false;
        }

        return in_array($paymentMethod, ['card', 'sbp'], true);
    }

    /**
     * Canonical RFC 8785 JCS-ready payload (zero floats).
     *
     * @return array<string, mixed>
     */
    public function toCanonicalPayload(): array
    {
        $canonicalLines = [];
        foreach ($this->lines as $line) {
            $canonicalLines[] = $line->toCanonicalArray();
        }

        return [
            'account_id' => $this->accountId,
            'base_revision_id' => $this->baseRevisionId,
            'billing_cycle' => $this->billingCycle->value,
            'catalog_version_id' => $this->catalogVersionId,
            'closing_document_kind' => $this->closingDocumentKind,
            'currency' => $this->currency,
            'discount_minor' => $this->discountMinor->toInt(),
            'effective_at' => $this->effectiveAt->format('Y-m-d\TH:i:s\Z'),
            'lines' => $canonicalLines,
            'previous_invoice_voided' => $this->previousInvoiceVoided,
            'proration_anchor_at' => $this->prorationAnchorAt?->format('Y-m-d\TH:i:s\Z'),
            'proration_factor' => $this->prorationFactor?->simplified()->__toString(),
            'proration_net_minor' => $this->prorationNet->toInt(),
            'seller_tax_regime' => $this->sellerTaxRegime->value,
            'subtotal_net_minor' => $this->subtotalNet->toInt(),
            'total_gross_minor' => $this->totalGross->toInt(),
            'total_net_minor' => $this->totalNet->toInt(),
            'total_vat_minor' => $this->totalVat->toInt(),
        ];
    }
}
