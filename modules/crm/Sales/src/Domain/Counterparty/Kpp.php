<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Sales\Domain\Counterparty;

use InvalidArgumentException;

final readonly class Kpp
{
    public function __construct(public string $value)
    {
        if (preg_match('/\A[0-9]{4}[0-9A-Z]{2}[0-9]{3}\z/', $value) !== 1) {
            throw new InvalidArgumentException('Invalid KPP format.');
        }
    }
}
