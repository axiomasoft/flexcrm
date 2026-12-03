<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Sales\Domain\Counterparty;

use InvalidArgumentException;

final readonly class Ogrn
{
    public function __construct(public string $value)
    {
        $length = strlen($value);
        if (preg_match('/\A(?:[0-9]{13}|[0-9]{15})\z/', $value) !== 1 || trim($value, '0') === '') {
            throw new InvalidArgumentException('OGRN or OGRNIP must contain 13 or 15 digits.');
        }
        $divisor = $length === 13 ? 11 : 13;
        $remainder = 0;
        for ($index = 0; $index < $length - 1; $index++) {
            $remainder = ($remainder * 10 + (int) $value[$index]) % $divisor;
        }
        if ($remainder % 10 !== (int) $value[$length - 1]) {
            throw new InvalidArgumentException('Invalid OGRN or OGRNIP checksum.');
        }
    }
}
