<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Commerce\Domain;

use FlexCrm\Modules\Commerce\Infrastructure\CommercePersistenceErrorMapper;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexCrm\Modules\Commerce\Domain\Problems\CommerceProblems;
enum StockModePolicy: string
{
    case Inventory = 'inventory';
    case Unlimited = 'unlimited';

    public static function validate(mixed $value): self
    {
        return (is_string($value) ? self::tryFrom($value) : null) ?? throw CommerceProblems::invalid();
    }
}
