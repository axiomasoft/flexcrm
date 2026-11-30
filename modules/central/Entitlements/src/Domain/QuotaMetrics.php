<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Entitlements\Domain;

use Brick\Math\BigDecimal;
use Brick\Math\BigInteger;
use InvalidArgumentException;

final class QuotaMetrics
{
    public const string SEAT_METRIC = 'org.seats.max';
    public const string STORAGE_ACTIVE = 'storage.active_bytes';
    public const string STORAGE_LEGAL_HOLD = 'storage.legal_hold_bytes';

    /** @var list<string> */
    public const array CAPACITY_METRICS = [
        'org.companies.max',
        'ai.agents.max',
        'vert.construction.objects.max',
    ];

    /** @var array<string, string> */
    public const array CAPACITY_ISSUERS = [
        'org.companies.max' => 'crm',
        'ai.agents.max' => 'ai',
        'vert.construction.objects.max' => 'crm',
    ];

    public static function issuerForCapacity(string $metric): ?string
    {
        return self::CAPACITY_ISSUERS[$metric] ?? null;
    }

    public static function unsignedBytes(mixed $value): BigInteger
    {
        if (!is_string($value) || preg_match('/\A(?:0|[1-9][0-9]{0,37})\z/', $value) !== 1) {
            throw new InvalidArgumentException('Byte counts must be unsigned decimal strings.');
        }

        return BigInteger::of($value);
    }

    public static function exceedsStorageLimit(mixed $activeBytes, mixed $requestedBytes, mixed $gibLimit): bool
    {
        $total = self::unsignedBytes($activeBytes)->plus(self::unsignedBytes($requestedBytes));
        if ($gibLimit === null) {
            return false;
        }
        if (!is_string($gibLimit) || preg_match('/\A(?:0|[1-9][0-9]{0,37})(?:\.[0-9]{1,8})?\z/', $gibLimit) !== 1) {
            throw new InvalidArgumentException('The storage limit must be an exact GiB quantity.');
        }

        return BigDecimal::of($total)->isGreaterThan(BigDecimal::of($gibLimit)->multipliedBy('1073741824'));
    }
}
