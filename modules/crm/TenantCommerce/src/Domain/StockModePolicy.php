<?php

declare(strict_types=1);

namespace FlexCrm\Modules\TenantCommerce\Domain;

enum StockModePolicy: string
{
    case Inventory = 'inventory';
    case Unlimited = 'unlimited';

    public static function validate(mixed $value): self
    {
        return (is_string($value) ? self::tryFrom($value) : null) ?? throw TenantCommerceException::invalid();
    }
}
