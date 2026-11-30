<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Entitlements\Domain;

use Brick\Math\BigInteger;
use InvalidArgumentException;

final class Limit
{
    public static function decimal(mixed $value): string
    {
        if (!is_string($value) || preg_match('/\A(?:0|[1-9][0-9]{0,37})\z/', $value) !== 1) {
            throw new InvalidArgumentException('Expected an unsigned decimal string of at most 38 digits.');
        }

        return $value;
    }

    public static function combine(mixed $base, mixed $extra, string $operation): ?string
    {
        $base = $base === null ? null : self::decimal($base);
        $extra = $extra === null ? null : self::decimal($extra);
        if ($base === null || $extra === null) {
            return null;
        }
        $left = BigInteger::of($base);
        $right = BigInteger::of($extra);
        $total = match ($operation) {
            'sum' => $left->plus($right),
            'max' => $left->isGreaterThan($right) ? $left : $right,
            default => throw new InvalidArgumentException('Unknown add-on limit operation.'),
        };

        return self::decimal((string) $total);
    }
}
