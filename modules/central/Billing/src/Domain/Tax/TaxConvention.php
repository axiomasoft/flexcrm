<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Billing\Domain\Tax;

enum TaxConvention: string
{
    case Exclusive = 'exclusive';
    case Inclusive = 'inclusive';
    case NoneDeclared = 'none_declared';
}
