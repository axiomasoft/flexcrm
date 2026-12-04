<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Commerce\Application\Actions;

use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Problem\ProblemCategory;
use FlexCrm\Modules\Commerce\Application\Services\DealQuoteSnapshotSyncService;
use FlexCrm\Modules\Commerce\Application\Services\TaxRateResolverService;
use FlexCrm\Modules\Commerce\Domain\Contracts\QuoteRepository;
use FlexCrm\Modules\Commerce\Domain\Entities\QuoteLineItem;
use FlexCrm\Modules\Commerce\Domain\Problems\CommerceProblems;
use FlexCrm\Sdk\Attributes\ExposeMcp;
use FlexCrm\Sdk\Attributes\ExposeRest;
use FlexCrm\Sdk\Attributes\ExposeWire;
use FlexCrm\Sdk\Attributes\FromRoute;
use FlexCrm\Sdk\Attributes\HitlPolicy;
use FlexCrm\Sdk\Attributes\HttpMethod;
use FlexCrm\Sdk\Attributes\IdempotencyPolicy;
use FlexCrm\Sdk\Attributes\Operation;
use FlexCrm\Sdk\Attributes\RequiresEntitlement;
use FlexCrm\Sdk\Attributes\RequiresPermission;
use FlexCrm\Sdk\Operations\OperationContext;

final readonly class SyncQuoteLineInput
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

final readonly class SyncDealQuoteItemsInput
{
    /**
     * @param  list<SyncQuoteLineInput>  $lines
     */
    public function __construct(
        #[FromRoute]
        public string $quoteId,
        public string $dealId,
        public int $expectedVersion,
        public array $lines,
        public int $documentDiscountMinor = 0,
        public ?string $shipmentTaxDate = null,
        public string $taxMode = 'standard',
        public bool $vatIncluded = false,
        public bool $preserveHistoricalRates = true,
    ) {}
}

final readonly class SyncDealQuoteItemsOutput
{
    public function __construct(
        public string $quoteId,
        public string $dealId,
        public int $newVersion,
        public string $shipmentTaxDate,
        public string $currency,
        public int $totalNetMinor,
        public int $totalVatMinor,
        public int $totalGrossMinor,
        public string $emittedEventType,
    ) {}
}

#[Operation(
    id: 'commerce.quotes.sync_deal_items',
    mutation: true,
    idempotency: IdempotencyPolicy::REQUIRED_JCS_24H,
    hitl: HitlPolicy::OPTIONAL_ELICITATION,
    transactional: true,
    defaultTimeoutMs: 5000,
    summary: 'Recalculate quote items with BigDecimal/Hamilton math and emit commerce.quote.synced.v1.',
)]
#[ExposeRest(method: HttpMethod::POST, path: '/api/v1/commerce/quotes/{quoteId}/sync-deal-items')]
#[ExposeWire(path: '/internal/v1/commerce/quotes/sync-deal-items', allowedCallers: ['crm', 'ai'], mutation: true)]
#[ExposeMcp(
    name: 'commerce_sync_deal_items',
    description: 'Recalculate commercial quote line items with BigDecimal math and sync to Sales deal.',
    readOnlyHint: false,
    destructiveHint: false,
    idempotentHint: true,
)]
#[RequiresPermission(permissionKey: 'commerce.quote.edit', resourceParam: 'quoteId')]
#[RequiresEntitlement(featureKey: 'commerce.core.enabled', appSlot: 'app:commerce', requiresUserSeat: true)]
final readonly class SyncDealQuoteItemsAction
{
    public function __construct(
        private QuoteRepository $quotes,
        private TaxRateResolverService $taxRates = new TaxRateResolverService(),
        private DealQuoteSnapshotSyncService $syncService = new DealQuoteSnapshotSyncService(),
    ) {}

    #[\NoDiscard]
    public function execute(SyncDealQuoteItemsInput $input, OperationContext $ctx): SyncDealQuoteItemsOutput
    {
        $companyId = $ctx->activeCompanyId?->value ?? throw new DomainProblem(
            category: ProblemCategory::Authorization,
            errorCode: 'commerce.active_company_required',
            detail: 'Syncing quote items requires an active company scope.',
        );

        $quote = $this->quotes->findForUpdate($companyId, $input->quoteId)
            ?? throw CommerceProblems::missing(sprintf('Commercial quote "%s" was not found.', $input->quoteId));

        if ($quote->version !== $input->expectedVersion) {
            throw new DomainProblem(
                category: ProblemCategory::Conflict,
                errorCode: 'commerce.version_conflict',
                detail: sprintf('Quote "%s" expected version %d, found %d.', $quote->id, $input->expectedVersion, $quote->version),
            );
        }

        if ($quote->dealId !== null && $quote->dealId !== $input->dealId) {
            throw CommerceProblems::conflict('Quote is bound to a different Sales deal.');
        }

        $existingByProduct = [];
        foreach ($quote->lines as $existingLine) {
            $existingByProduct[$existingLine->productRef] = $existingLine;
        }

        $effectiveDate = $input->shipmentTaxDate ?? $quote->shipmentTaxDate;
        $rawLines = array_map(
            static fn (SyncQuoteLineInput $line): array => [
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
            quoteId: $quote->id,
            shipmentTaxDate: $effectiveDate,
            currency: $quote->currency,
            rawLines: $rawLines,
            documentDiscountMinor: $input->documentDiscountMinor,
            defaultTaxMode: $input->taxMode,
            defaultVatIncluded: $input->vatIncluded,
            preserveHistoricalRates: $input->preserveHistoricalRates,
            existingByProductRef: $existingByProduct,
        );

        $updated = $quote->withRecalculatedLines(
            lines: $calculated['lines'],
            totals: $calculated['totals'],
            shipmentTaxDate: $effectiveDate,
        );

        $saved = $this->quotes->saveWithVersion($updated, $input->expectedVersion);
        $event = $this->syncService->syncToDeal($saved, $ctx);

        return new SyncDealQuoteItemsOutput(
            quoteId: $saved->id,
            dealId: $input->dealId,
            newVersion: $saved->version,
            shipmentTaxDate: $saved->shipmentTaxDate,
            currency: $saved->currency,
            totalNetMinor: $saved->totals->netMinor,
            totalVatMinor: $saved->totals->vatMinor,
            totalGrossMinor: $saved->totals->grossMinor,
            emittedEventType: $event?->eventType() ?? 'commerce.quote.synced.v1',
        );
    }
}
