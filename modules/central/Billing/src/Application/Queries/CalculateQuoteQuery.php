<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Billing\Application\Queries;

use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Problem\ProblemCategory;
use FlexCrm\Modules\Billing\Application\Contracts\TariffPriceCalculator;
use FlexCrm\Modules\Billing\Domain\ValueObjects\TariffQuoteBreakdown;
use FlexCrm\Sdk\Attributes\ExposeMcp;
use FlexCrm\Sdk\Attributes\ExposeRest;
use FlexCrm\Sdk\Attributes\HitlPolicy;
use FlexCrm\Sdk\Attributes\HttpMethod;
use FlexCrm\Sdk\Attributes\IdempotencyPolicy;
use FlexCrm\Sdk\Attributes\Operation;
use FlexCrm\Sdk\Attributes\RequiresPermission;
use FlexCrm\Sdk\Operations\OperationContext;

final readonly class QuoteItemSpec
{
    public function __construct(
        public string $slotKey,
        public int $quantity,
        public int $unitPriceMinor,
        public int $flatFeeMinor = 0,
        public string $tierMode = 'flat_unit',
        public string $taxCategory = 'software_license',
        public string $revenueRecognition = 'ratable',
        public string $sellerRef = 'flexcrm',
        public string $trustTier = 'first_party_core',
        public int $revenueShareBps = 0,
    ) {}
}

final readonly class CalculateQuoteInput
{
    /**
     * @param list<QuoteItemSpec> $items
     */
    public function __construct(
        public array $items,
        public string $billingCycle = 'monthly',
        public string $currency = 'RUB',
        public string $sellerTaxRegime = 'osno_vat_22',
        public bool $softwareRegistryExempt = false,
        public ?string $catalogVersionId = null,
        public ?string $baseRevisionId = null,
        public bool $lockQuote = false,
    ) {}
}

final readonly class QuoteLineOutputItem
{
    public function __construct(
        public string $lineKey,
        public string $slotKey,
        public string $lineKind,
        public int $quantity,
        public int $netMinor,
        public int $vatMinor,
        public int $grossMinor,
        public string $taxRegime,
        public string $revenueRecognition,
        public string $sellerRef,
    ) {}
}

final readonly class CalculateQuoteOutput
{
    /**
     * @param list<QuoteLineOutputItem> $lines
     */
    public function __construct(
        public ?string $quoteId,
        public string $quoteJcsHash,
        public string $currency,
        public string $billingCycle,
        public string $closingDocumentKind,
        public int $subtotalNetMinor,
        public int $discountMinor,
        public int $prorationNetMinor,
        public int $totalNetMinor,
        public int $totalVatMinor,
        public int $totalGrossMinor,
        public ?string $expiresAt,
        public array $lines,
    ) {}
}

#[Operation(
    id: 'billing.quote.calculate',
    mutation: false,
    idempotency: IdempotencyPolicy::NONE,
    hitl: HitlPolicy::NONE,
    transactional: false,
    summary: 'Calculate an exact rational Modular Tariff v2 quote with optional 15-minute JCS lock.',
)]
#[ExposeRest(method: HttpMethod::POST, path: '/api/v1/billing/quotes/calculate')]
#[ExposeMcp(
    name: 'tariffs_calculate_quote',
    description: 'Calculate an exact minor-unit tariff quote across base plans, app slots, discounts, proration, and VAT.',
    readOnlyHint: true,
)]
#[RequiresPermission('billing.quote.calculate')]
final readonly class CalculateQuoteQuery
{
    public function __construct(
        private TariffPriceCalculator $calculator,
    ) {}

    #[\NoDiscard]
    public function execute(CalculateQuoteInput $in, OperationContext $ctx): CalculateQuoteOutput
    {
        if ($in->items === []) {
            throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'billing.empty_quote_items',
                detail: 'Quote calculation requires at least one component line item.',
            );
        }

        $itemsPayload = [];
        foreach ($in->items as $item) {
            $itemsPayload[] = [
                'slot_key' => $item->slotKey,
                'quantity' => $item->quantity,
                'unit_price_minor' => $item->unitPriceMinor,
                'flat_fee_minor' => $item->flatFeeMinor,
                'tier_mode' => $item->tierMode,
                'tax_category' => $item->taxCategory,
                'revenue_recognition' => $item->revenueRecognition,
                'seller_ref' => $item->sellerRef,
                'trust_tier' => $item->trustTier,
                'revenue_share_bps' => $item->revenueShareBps,
            ];
        }

        $breakdown = $this->calculator->calculate([
            'account_id' => $ctx->accountId->value,
            'catalog_version_id' => $in->catalogVersionId ?? 'v2-published',
            'base_revision_id' => $in->baseRevisionId,
            'billing_cycle' => $in->billingCycle,
            'currency' => $in->currency,
            'seller_tax_regime' => $in->sellerTaxRegime,
            'software_registry_exempt' => $in->softwareRegistryExempt,
            'lock_quote' => $in->lockQuote,
            'items' => $itemsPayload,
        ]);

        if (!$breakdown instanceof TariffQuoteBreakdown) {
            throw new DomainProblem(
                category: ProblemCategory::Internal,
                errorCode: 'billing.unexpected_quote_result',
                detail: 'TariffPriceCalculator returned an unexpected quote breakdown type.',
            );
        }

        $lines = [];
        foreach ($breakdown->lines as $line) {
            $lines[] = new QuoteLineOutputItem(
                lineKey: $line->lineKey,
                slotKey: $line->slotKey,
                lineKind: $line->lineKind,
                quantity: $line->quantity,
                netMinor: $line->net->toInt(),
                vatMinor: $line->vat->toInt(),
                grossMinor: $line->gross->toInt(),
                taxRegime: $line->taxRegime->value,
                revenueRecognition: $line->revenueRecognition,
                sellerRef: $line->sellerRef,
            );
        }

        return new CalculateQuoteOutput(
            quoteId: $breakdown->quoteId,
            quoteJcsHash: $breakdown->quoteJcsHash,
            currency: $breakdown->currency,
            billingCycle: $breakdown->billingCycle->value,
            closingDocumentKind: $breakdown->closingDocumentKind,
            subtotalNetMinor: $breakdown->subtotalNet->toInt(),
            discountMinor: $breakdown->discountMinor->toInt(),
            prorationNetMinor: $breakdown->prorationNet->toInt(),
            totalNetMinor: $breakdown->totalNet->toInt(),
            totalVatMinor: $breakdown->totalVat->toInt(),
            totalGrossMinor: $breakdown->totalGross->toInt(),
            expiresAt: $breakdown->expiresAt?->format('Y-m-d\TH:i:s\Z'),
            lines: $lines,
        );
    }
}
