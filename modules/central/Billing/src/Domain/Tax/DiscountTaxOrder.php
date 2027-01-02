<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Billing\Domain\Tax;

enum DiscountTaxOrder: string
{
    case DiscountBeforeTax = 'discount_before_tax';
    case TaxBeforeDiscount = 'tax_before_discount';
}
