<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Sales\Domain\Counterparty;

use InvalidArgumentException;

final readonly class Inn
{
    public function __construct(public string $value)
    {
        if (preg_match('/\A(?:[0-9]{10}|[0-9]{12})\z/', $value) !== 1 || trim($value, '0') === '') {
            throw new InvalidArgumentException('INN must contain 10 or 12 digits.');
        }
        $checks = strlen($value) === 10
            ? [[2, 4, 10, 3, 5, 9, 4, 6, 8]]
            : [[7, 2, 4, 10, 3, 5, 9, 4, 6, 8], [3, 7, 2, 4, 10, 3, 5, 9, 4, 6, 8]];
        foreach ($checks as $weights) {
            $sum = 0;
            foreach ($weights as $index => $weight) {
                $sum += (int) $value[$index] * $weight;
            }
            if ($sum % 11 % 10 !== (int) $value[count($weights)]) {
                throw new InvalidArgumentException('Invalid INN checksum.');
            }
        }
    }
}
