<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Commerce\Application\Queries;

use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Problem\ProblemCategory;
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

final readonly class GetQuoteInput
{
    public function __construct(
        #[FromRoute]
        public string $quoteId,
    ) {}
}

final readonly class QuoteLineItemOutput
{
    public function __construct(
        public string $lineId,
        public int $lineNo,
        public string $productRef,
        public string $title,
        public ?string $sku,
        public string $qtyFixed6,
        public int $unitMinor,
        public int $lineDiscountMinor,
        public int $vatRateNum,
        public int $vatRateDen,
        public int $netMinor,
        public int $vatMinor,
        public int $grossMinor,
    ) {}
}

final readonly class GetQuoteOutput
{
    /**
     * @param  list<QuoteLineItemOutput>  $lines
     */
    public function __construct(
        public string $quoteId,
        public ?string $dealId,
        public string $quoteNumber,
        public string $status,
        public string $shipmentTaxDate,
        public string $currency,
        public int $version,
        public int $totalNetMinor,
        public int $totalVatMinor,
        public int $totalGrossMinor,
        public array $lines,
    ) {}
}

#[Operation(
    id: 'commerce.quotes.get',
    mutation: false,
    idempotency: IdempotencyPolicy::NONE,
    hitl: HitlPolicy::NONE,
    transactional: true,
    defaultTimeoutMs: 3000,
    summary: 'Fetch a B2B commercial quote with locked rational VAT lines.',
)]
#[ExposeRest(method: HttpMethod::GET, path: '/api/v1/commerce/quotes/{quoteId}')]
#[ExposeWire(path: '/internal/v1/commerce/quotes/get', allowedCallers: ['crm', 'ai'], mutation: false)]
#[ExposeMcp(
    name: 'commerce_get_quote',
    description: 'Read a B2B commercial quote with locked rational VAT rates and line totals.',
    readOnlyHint: true,
    destructiveHint: false,
    idempotentHint: true,
)]
#[RequiresPermission(permissionKey: 'commerce.quote.view', resourceParam: 'quoteId')]
#[RequiresEntitlement(featureKey: 'commerce.core.enabled', appSlot: 'app:commerce', requiresUserSeat: true)]
final readonly class GetQuoteQuery
{
    public function __construct(
        private QuoteRepository $quotes,
    ) {}

    #[\NoDiscard]
    public function execute(GetQuoteInput $input, OperationContext $ctx): GetQuoteOutput
    {
        $companyId = $ctx->activeCompanyId?->value ?? throw new DomainProblem(
            category: ProblemCategory::Authorization,
            errorCode: 'commerce.active_company_required',
            detail: 'Reading a commercial quote requires an active company scope.',
        );

        $quote = $this->quotes->findById($companyId, $input->quoteId)
            ?? throw CommerceProblems::missing(sprintf('Commercial quote "%s" was not found.', $input->quoteId));

        $lines = array_map(
            static fn (QuoteLineItem $item): QuoteLineItemOutput => new QuoteLineItemOutput(
                lineId: $item->id,
                lineNo: $item->lineNo,
                productRef: $item->productRef,
                title: $item->title,
                sku: $item->sku,
                qtyFixed6: $item->qtyFixed6,
                unitMinor: $item->unitMinor,
                lineDiscountMinor: $item->lineDiscountMinor,
                vatRateNum: $item->vatRate->numerator,
                vatRateDen: $item->vatRate->denominator,
                netMinor: $item->totals->netMinor,
                vatMinor: $item->totals->vatMinor,
                grossMinor: $item->totals->grossMinor,
            ),
            $quote->lines,
        );

        return new GetQuoteOutput(
            quoteId: $quote->id,
            dealId: $quote->dealId,
            quoteNumber: $quote->quoteNumber,
            status: $quote->status,
            shipmentTaxDate: $quote->shipmentTaxDate,
            currency: $quote->currency,
            version: $quote->version,
            totalNetMinor: $quote->totals->netMinor,
            totalVatMinor: $quote->totals->vatMinor,
            totalGrossMinor: $quote->totals->grossMinor,
            lines: $lines,
        );
    }
}
