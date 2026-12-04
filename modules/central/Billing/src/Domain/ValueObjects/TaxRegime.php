<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Billing\Domain\ValueObjects;

use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Problem\ProblemCategory;

/**
 * Canonical Russian Federation tax regimes for Control Plane SaaS billing (`ADR-N22`, 425-ФЗ, ст. 149 п. 2 пп. 26 НК РФ).
 * Strictly integer VAT percentages and basis points (zero floats).
 */
enum TaxRegime: string
{
    case VatExempt149226 = 'vat_exempt_149_2_26';
    case Vat0 = 'vat_0';
    case UsnNoVat = 'usn_no_vat';
    case UsnVat5 = 'usn_vat_5';
    case UsnVat7 = 'usn_vat_7';
    case Vat22 = 'vat_22';

    public const string CATEGORY_SOFTWARE_LICENSE = 'ru_registry_software_license';
    public const string CATEGORY_STANDARD_SERVICE = 'taxable_standard_service';
    public const string CATEGORY_USAGE_METERED_POOL = 'usage_metered_pool';

    /** @var list<string> */
    public const array VALID_TAX_CATEGORIES = [
        self::CATEGORY_SOFTWARE_LICENSE,
        self::CATEGORY_STANDARD_SERVICE,
        self::CATEGORY_USAGE_METERED_POOL,
    ];

    public function vatRatePercent(): int
    {
        return match ($this) {
            self::VatExempt149226, self::Vat0, self::UsnNoVat => 0,
            self::UsnVat5 => 5,
            self::UsnVat7 => 7,
            self::Vat22 => 22,
        };
    }

    public function vatRateBps(): int
    {
        return $this->vatRatePercent() * 100;
    }

    public function isVatExempt(): bool
    {
        return $this->vatRatePercent() === 0;
    }

    /**
     * ЭДО УПД 5.03 (`970@`) status code: `1` (счёт-фактура + передаточный документ, с НДС)
     * vs `2` (передаточный документ, без НДС / освобождение по ст. 149 НК РФ).
     */
    public function upd503Status(): int
    {
        return $this->vatRatePercent() > 0 ? 1 : 2;
    }

    /**
     * Enforces Anti-Blocker #3: forbids combining software license (`ru_registry_software_license`)
     * and standard taxable service (`taxable_standard_service`) within a single SKU / quote line.
     *
     * @param list<string> $declaredCategories
     */
    public static function assertSingleTaxCategory(string $primaryCategory, array $declaredCategories = []): string
    {
        $tokens = [];
        if ($primaryCategory !== '') {
            foreach (preg_split('/[\s,+|;\/]+/', trim($primaryCategory)) ?: [] as $part) {
                if ($part !== '') {
                    $tokens[] = $part;
                }
            }
        }
        foreach ($declaredCategories as $cat) {
            if ($cat !== '') {
                $tokens[] = trim($cat);
            }
        }

        $distinct = array_values(array_unique($tokens));
        if (count($distinct) > 1) {
            throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'billing.mixed_tax_category_forbidden',
                detail: 'Mixing software license and taxable service categories in a single SKU line is forbidden.',
                context: ['categories' => $distinct],
                httpStatusOverride: 422,
            );
        }

        $resolved = $distinct[0] ?? '';
        if (!in_array($resolved, self::VALID_TAX_CATEGORIES, true)) {
            throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'billing.invalid_tax_category',
                detail: sprintf('Unsupported SKU tax category "%s".', $resolved),
                context: ['tax_category' => $resolved],
                httpStatusOverride: 422,
            );
        }

        return $resolved;
    }

    /**
     * Resolves the effective line-level `TaxRegime` given seller tax regime, SKU tax category,
     * and whether Russian Software Registry exemption (`149-2-26`) applies.
     *
     * @param list<string> $declaredCategories
     */
    public static function resolveForComponent(
        self $sellerRegime,
        string $taxCategory,
        bool $softwareRegistryExempt = false,
        ?self $explicitLineRegime = null,
        array $declaredCategories = [],
    ): self {
        $validCategory = self::assertSingleTaxCategory($taxCategory, $declaredCategories);

        if ($explicitLineRegime !== null) {
            return $explicitLineRegime;
        }

        if ($validCategory === self::CATEGORY_SOFTWARE_LICENSE && $softwareRegistryExempt) {
            return self::VatExempt149226;
        }

        return $sellerRegime;
    }
}
