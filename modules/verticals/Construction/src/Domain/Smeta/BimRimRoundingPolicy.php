<?php

declare(strict_types=1);

namespace FlexCrm\Verticals\Construction\Domain\Smeta;

use InvalidArgumentException;
use OverflowException;

final class BimRimRoundingPolicy
{
    public function decimal(mixed $value): string
    {
        if (!is_string($value) || !preg_match('/\A(?:0|[1-9][0-9]{0,10})(?:\.[0-9]{1,7})?\z/', $value)) {
            throw new InvalidArgumentException('Expected an unsigned numeric(18,7) decimal string.');
        }
        return $value;
    }

    public function round(string $value, int $scale): string
    {
        // All estimate inputs and intermediate monetary amounts are nonnegative.
        return bcadd($value, '0.'.str_repeat('0', $scale).'5', $scale);
    }

    public function product(array $factors): string
    {
        if (!array_is_list($factors) || count($factors) > 16) {
            throw new InvalidArgumentException('Invalid coefficient list.');
        }
        $product = '1';
        foreach ($factors as $index => $factor) {
            $product = bcmul($product, $this->decimal($factor), 7 * ($index + 1));
        }
        return $this->decimal($this->round($product, 7));
    }

    public function rate(string $rate, array $factors, string $mode): string
    {
        $scale = match ($mode) {
            'integer' => 0,
            'scale_2' => 2,
            'scale_7' => 7,
            default => throw new InvalidArgumentException('Invalid NR/SP rate mode.'),
        };

        return $this->round(bcmul($this->decimal($rate), $this->product($factors), 14), $scale);
    }

    public function minor(string $rubles): string
    {
        $minor = bcmul($this->round($rubles, 2), '100', 0);
        if (bccomp($minor, '9223372036854775807', 0) > 0) {
            throw new OverflowException('Estimate amount exceeds bigint.');
        }
        return $minor;
    }
}
