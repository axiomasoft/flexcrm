<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Commerce\Application\Actions;

use FlexChassis\Kernel\Identifiers\UuidV7;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Problem\ProblemCategory;
use FlexCrm\Modules\Commerce\Application\Services\DealQuoteSnapshotSyncService;
use FlexCrm\Modules\Commerce\Application\Services\TaxRateResolverService;
use FlexCrm\Modules\Commerce\Domain\Contracts\QuoteRepository;
use FlexCrm\Modules\Commerce\Domain\Entities\CommercialQuote;
use FlexCrm\Sdk\Attributes\ExposeMcp;
use FlexCrm\Sdk\Attributes\ExposeRest;
use FlexCrm\Sdk\Attributes\ExposeWire;
use FlexCrm\Sdk\Attributes\HitlPolicy;
use FlexCrm\Sdk\Attributes\HttpMethod;
use FlexCrm\Sdk\Attributes\IdempotencyPolicy;
use FlexCrm\Sdk\Attributes\Operation;
use FlexCrm\Sdk\Attributes\RequiresEntitlement;
use FlexCrm\Sdk\Attributes\RequiresPermission;
use FlexCrm\Sdk\Operations\OperationContext;

final readonly class QuoteLineInput
{
    public function __construct(
        public string $productRef,
        public string $title,
        public string $qtyFixed6,
        public int $unitMinor,
        public ?string $sku = null,
        public int $lineDiscountMinor = 0,
        public ?string $taxMode = null,
        public ?bool $vatIncluded = null,
        public ?int $vatRateNum = null,
        public ?int $vatRateDen = null,
    ) {}
}

final readonly class CreateQuoteFromDealInput
{
    /**
     * @param  list<QuoteLineInput>  $lines
     */
    public function __construct(
        public string $dealId,
        public string $shipmentTaxDate,
        public string $currency = 'RUB',
        public array $lines = [],
        public int $documentDiscountMinor = 0,
        public string $taxMode = 'standard',
        public bool $vatIncluded = false,
        public ?string $quoteNumber = null,
    ) {}
}

final readonly class CreateQuoteFromDealOutput
{
    public function __construct(
        public string $quoteId,
        public string $dealId,
        public string $quoteNumber,
        public string $status,
        public string $shipmentTaxDate,
        public string $currency,
        public int $version,
        public int $totalNetMinor,
        public int $totalVatMinor,
        public int $totalGrossMinor,
        public bool $syncedToDeal,
    ) {}
}

#[Operation(
    id: 'commerce.quotes.create_from_deal',
    mutation: true,
    idempotency: IdempotencyPolicy::REQUIRED_JCS_24H,
    hitl: HitlPolicy::OPTIONAL_ELICITATION,
    transactional: true,
    defaultTimeoutMs: 5000,
    summary: 'Create a B2B commercial quote linked to a Sales deal and emit commerce.quote.synced.v1.',
)]
#[ExposeRest(method: HttpMethod::POST, path: '/api/v1/commerce/quotes/from-deal', successStatus: 201)]
#[ExposeWire(path: '/internal/v1/commerce/quotes/create-from-deal', allowedCallers: ['crm', 'ai'], mutation: true)]
#[ExposeMcp(
    name: 'commerce_create_quote_from_deal',
    description: 'Create a B2B commercial quote linked to a Sales deal with RF 2026 VAT math.',
    readOnlyHint: false,
    destructiveHint: false,
    idempotentHint: true,
)]
#[RequiresPermission(permissionKey: 'commerce.quote.create', resourceParam: 'dealId')]
#[RequiresEntitlement(featureKey: 'commerce.core.enabled', appSlot: 'app:commerce', requiresUserSeat: true)]
final readonly class CreateQuoteFromDealAction
{
    public function __construct(
        private QuoteRepository $quotes,
        private TaxRateResolverService $taxRates = new TaxRateResolverService(),
        private DealQuoteSnapshotSyncService $syncService = new DealQuoteSnapshotSyncService(),
    ) {}

    #[\NoDiscard]
    public function execute(CreateQuoteFromDealInput $input, OperationContext $ctx): CreateQuoteFromDealOutput
    {
        $companyId = $ctx->activeCompanyId?->value ?? throw new DomainProblem(
            category: ProblemCategory::Authorization,
            errorCode: 'commerce.active_company_required',
            detail: 'Creating a commercial quote requires an active company scope.',
        );

        $quoteId = UuidV7::generate();
        $quoteNumber = $input->quoteNumber ?? ('Q-'.strtoupper(substr(str_replace('-', '', $quoteId), 0, 8)));

        $rawLines = array_map(
            static fn (QuoteLineInput $line): array => [
                'product_ref' => $line->productRef,
                'title' => $line->title,
                'sku' => $line->sku,
                'qty_fixed6' => $line->qtyFixed6,
                'unit_minor' => $line->unitMinor,
                'line_discount_minor' => $line->lineDiscountMinor,
                'tax_mode' => $line->taxMode,
                'vat_included' => $line->vatIncluded,
                'vat_rate_num' => $line->vatRateNum,
                'vat_rate_den' => $line->vatRateDen,
            ],
            $input->lines,
        );

        $calculated = $this->taxRates->calculateQuoteLines(
            companyId: $companyId,
            quoteId: $quoteId,
            shipmentTaxDate: $input->shipmentTaxDate,
            currency: $input->currency,
            rawLines: $rawLines,
            documentDiscountMinor: $input->documentDiscountMinor,
            defaultTaxMode: $input->taxMode,
            defaultVatIncluded: $input->vatIncluded,
        );

        $quote = new CommercialQuote(
            id: $quoteId,
            companyId: $companyId,
            dealId: $input->dealId,
            quoteNumber: $quoteNumber,
            status: $calculated['lines'] === [] ? 'draft' : 'staged',
            shipmentTaxDate: $input->shipmentTaxDate,
            currency: $calculated['totals']->currency,
            totals: $calculated['totals'],
            lines: $calculated['lines'],
            version: 1,
            createdAt: gmdate('Y-m-d\TH:i:s\Z'),
            updatedAt: gmdate('Y-m-d\TH:i:s\Z'),
        );

        $saved = $this->quotes->save($quote);
        $syncEvent = $this->syncService->syncToDeal($saved, $ctx);

        return new CreateQuoteFromDealOutput(
            quoteId: $saved->id,
            dealId: $input->dealId,
            quoteNumber: $saved->quoteNumber,
            status: $saved->status,
            shipmentTaxDate: $saved->shipmentTaxDate,
            currency: $saved->currency,
            version: $saved->version,
            totalNetMinor: $saved->totals->netMinor,
            totalVatMinor: $saved->totals->vatMinor,
            totalGrossMinor: $saved->totals->grossMinor,
            syncedToDeal: $syncEvent !== null,
        );
    }
}
