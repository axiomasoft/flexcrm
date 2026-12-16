<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Billing\Application\Services;

use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Problem\ProblemCategory;
use FlexCrm\Modules\Billing\Application\Actions\AmendmentQuoteItemSpec;
use FlexCrm\Modules\Billing\Application\Actions\CreateAmendmentDraftInput;
use FlexCrm\Modules\Billing\Application\Contracts\TariffPriceCalculator;
use FlexCrm\Modules\Billing\Application\Queries\CalculateQuoteInput;
use FlexCrm\Modules\Billing\Application\Queries\QuoteItemSpec;
use FlexCrm\Modules\Billing\Domain\ValueObjects\TariffQuoteBreakdown;
use FlexCrm\Modules\Billing\Domain\ValueObjects\TaxRegime;
use FlexCrm\Modules\Entitlements\Domain\Contracts\CatalogRepository;

/** @phpstan-import-type ComponentEditionRecord from CatalogRepository */
final readonly class PublishedTariffQuotes
{
    public function __construct(
        private TariffPriceCalculator $calculator,
        private CatalogRepository $catalog,
    ) {}

    #[\NoDiscard]
    public function calculate(CalculateQuoteInput|CreateAmendmentDraftInput $in, string $accountId): TariffQuoteBreakdown
    {
        if ($in->items === []) {
            throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'billing.empty_quote_items',
                detail: 'Quote calculation requires at least one component line item.',
            );
        }

        if (($in instanceof CreateAmendmentDraftInput && $in->sellerRef !== 'flexcrm')
            || !in_array($in->sellerTaxRegime, ['osno_vat_22', TaxRegime::Vat22->value], true)
            || $in->softwareRegistryExempt
        ) {
            throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'billing.unsupported_seller_terms',
                detail: 'These seller terms require a verified tax profile.',
            );
        }

        $version = $this->catalog->findPublishedVersion();
        if ($version === null || ($in->catalogVersionId !== null && $in->catalogVersionId !== $version['id'])) {
            throw new DomainProblem(
                category: ProblemCategory::Conflict,
                errorCode: 'billing.catalog_version_unavailable',
                detail: 'Request a fresh quote for the published catalog version.',
            );
        }

        // The public DTO carries price hints. Only server-owned terms may reach a locked quote.
        $components = $this->catalog->findComponentsByVersion($version['id']);
        $items = [];
        foreach ($in->items as $item) {
            $component = $components[$item->slotKey] ?? null;
            $edition = array_column($component['editions'] ?? [], null, 'edition_code')['standard'] ?? null;
            if ($component === null || $edition === null || $component['availability_status'] !== 'ga'
                || isset($items[$item->slotKey]) || $item->quantity < 1
                || !$this->matchesEdition($item, $edition, $in->currency, $in->billingCycle)
                || !$this->isFirstParty($item)
            ) {
                throw new DomainProblem(
                    category: ProblemCategory::Validation,
                    errorCode: 'billing.catalog_item_mismatch',
                    detail: 'The requested item does not match the published catalog or seller terms.',
                );
            }
            $items[$item->slotKey] = [
                'slot_key' => $component['slot_key'],
                'edition_code' => $edition['edition_code'],
                'quantity' => $item->quantity,
                'flat_fee_minor' => $edition['flat_fee_minor'],
                'tier_mode' => $edition['tier_mode'],
                'min_qty' => $edition['min_qty'],
                'max_qty' => $edition['max_qty'],
                'unit_step' => $edition['unit_step'],
                'price_bands' => $edition['price_bands'],
                'tax_category' => $component['tax_category'],
                'revenue_recognition' => $component['revenue_recognition'],
            ];
        }

        $breakdown = $this->calculator->calculate([
            'account_id' => $accountId,
            'catalog_version_id' => $version['id'],
            'base_revision_id' => $in->baseRevisionId,
            'billing_cycle' => $in->billingCycle,
            'currency' => $in->currency,
            'seller_tax_regime' => TaxRegime::Vat22,
            'lock_quote' => $in instanceof CreateAmendmentDraftInput || $in->lockQuote,
            'items' => array_values($items),
        ]);
        if (!$breakdown instanceof TariffQuoteBreakdown) {
            throw new DomainProblem(
                category: ProblemCategory::Internal,
                errorCode: 'billing.unexpected_quote_result',
                detail: 'TariffPriceCalculator returned an unexpected quote breakdown type.',
            );
        }

        return $breakdown;
    }

    /** @param ComponentEditionRecord $edition */
    private function matchesEdition(
        QuoteItemSpec|AmendmentQuoteItemSpec $item,
        array $edition,
        string $currency,
        string $billingCycle,
    ): bool {
        return $edition['currency'] === $currency
            && in_array($billingCycle, $edition['billing_cycles'], true)
            && $item->unitPriceMinor === ($edition['price_bands'][0]['unit_price_minor'] ?? 0)
            && $item->flatFeeMinor === $edition['flat_fee_minor']
            && $item->tierMode === $edition['tier_mode'];
    }

    private function isFirstParty(QuoteItemSpec|AmendmentQuoteItemSpec $item): bool
    {
        return $item->sellerRef === 'flexcrm'
            && $item->trustTier === 'first_party_core'
            && $item->revenueShareBps === 0;
    }
}
