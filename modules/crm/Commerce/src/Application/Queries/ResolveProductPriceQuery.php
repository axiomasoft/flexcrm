<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Commerce\Application\Queries;

use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Problem\ProblemCategory;
use FlexCrm\Modules\Commerce\Application\Services\TaxRateResolverService;
use FlexCrm\Modules\Commerce\Domain\Contracts\CommerzPricingGateway;
use FlexCrm\Modules\Commerce\Domain\ValueObjects\MoneyLineTotals;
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

final readonly class ResolveProductPriceInput
{
    public function __construct(
        public string $variantId,
        public string $qtyFixed6 = '1.000000',
        public string $shipmentTaxDate = '2026-01-01',
        public string $taxMode = 'standard',
        public bool $vatIncluded = false,
        public string $currency = 'RUB',
        public ?string $priceListId = null,
        public ?string $customerRef = null,
    ) {}
}

final readonly class ResolveProductPriceOutput
{
    public function __construct(
        public string $variantId,
        public string $qtyFixed6,
        public int $unitMinor,
        public int $discountMinor,
        public string $currency,
        public string $shipmentTaxDate,
        public int $vatRateNum,
        public int $vatRateDen,
        public string $taxCode,
        public int $netMinor,
        public int $vatMinor,
        public int $grossMinor,
    ) {}
}

#[Operation(
    id: 'commerce.prices.resolve',
    mutation: false,
    idempotency: IdempotencyPolicy::NONE,
    hitl: HitlPolicy::NONE,
    transactional: true,
    defaultTimeoutMs: 3000,
    summary: 'Resolve unit/line price and RF 2026 rational VAT via Brick\\Math\\BigDecimal with zero floats.',
)]
#[ExposeRest(method: HttpMethod::POST, path: '/api/v1/commerce/prices/resolve')]
#[ExposeWire(path: '/internal/v1/commerce/prices/resolve', allowedCallers: ['crm', 'ai'], mutation: false)]
#[ExposeMcp(
    name: 'commerce_resolve_price',
    description: 'Resolve exact product price and RF 2026 VAT totals on shipment_tax_date using BigDecimal.',
    readOnlyHint: true,
    destructiveHint: false,
    idempotentHint: true,
)]
#[RequiresPermission(permissionKey: 'commerce.catalog.view', resourceParam: 'variantId')]
#[RequiresEntitlement(featureKey: 'commerce.core.enabled', appSlot: 'app:commerce', requiresUserSeat: true)]
final readonly class ResolveProductPriceQuery
{
    public function __construct(
        private CommerzPricingGateway $pricing,
        private TaxRateResolverService $taxRates = new TaxRateResolverService(),
    ) {}

    #[\NoDiscard]
    public function execute(ResolveProductPriceInput $input, OperationContext $ctx): ResolveProductPriceOutput
    {
        $companyId = $ctx->activeCompanyId?->value ?? throw new DomainProblem(
            category: ProblemCategory::Authorization,
            errorCode: 'commerce.active_company_required',
            detail: 'Resolving product price requires an active company scope.',
        );

        $price = $this->pricing->resolvePrice(
            companyId: $companyId,
            variantId: $input->variantId,
            qtyFixed6: $input->qtyFixed6,
            currency: $input->currency,
            priceListId: $input->priceListId,
            customerRef: $input->customerRef,
        );

        $vatRate = $this->taxRates->resolveForDate(
            shipmentTaxDate: $input->shipmentTaxDate,
            taxMode: $input->taxMode,
            included: $input->vatIncluded,
        );

        $totals = MoneyLineTotals::fromQuantityAndUnitPrice(
            qtyFixed6: $input->qtyFixed6,
            unitMinor: $price['unit_minor'],
            vatRate: $vatRate,
            lineDiscountMinor: $price['discount_minor'],
            currency: $price['currency'],
        );

        return new ResolveProductPriceOutput(
            variantId: $price['variant_id'],
            qtyFixed6: $input->qtyFixed6,
            unitMinor: $price['unit_minor'],
            discountMinor: $price['discount_minor'],
            currency: $totals->currency,
            shipmentTaxDate: $input->shipmentTaxDate,
            vatRateNum: $vatRate->numerator,
            vatRateDen: $vatRate->denominator,
            taxCode: $vatRate->taxCode,
            netMinor: $totals->netMinor,
            vatMinor: $totals->vatMinor,
            grossMinor: $totals->grossMinor,
        );
    }
}
