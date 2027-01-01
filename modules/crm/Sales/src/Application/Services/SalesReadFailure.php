<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Sales\Application\Services;

use Flex\Kernel\Problem\DomainProblem;
use Flex\Wire\WireError;

/**
 * An inaccessible related row can be omitted from a collection. A failed
 * authority check (e.g. stale grants or an outage) must abort the whole read.
 */
final class SalesReadFailure
{
    public static function deniesAuthorization(DomainProblem|WireError $error): bool
    {
        return in_array($error->errorCode, ['access.authorization_denied', 'sales.authorization_denied'], true)
            || ($error instanceof WireError && $error->errorCode === 'authorization_denied');
    }

    public static function hidesRecord(DomainProblem|WireError $error): bool
    {
        return self::deniesAuthorization($error)
            || in_array($error->errorCode, ['access.resource_not_found', 'sales.resource_not_found', 'sales.deal_not_found'], true)
            || ($error instanceof WireError && $error->errorCode === 'resource_not_found');
    }

    /** Capability probes also hide controls excluded by tariff or role. */
    public static function deniesCapability(DomainProblem|WireError $error): bool
    {
        $status = $error instanceof DomainProblem ? $error->httpStatus() : $error->status;

        return in_array($status, [403, 404], true)
            || self::hidesRecord($error)
            || in_array($error->errorCode, [
                'access.tariff_feature_disabled',
                'access.seat_frozen_over_quota',
                'entitlements.tariff_feature_disabled',
            ], true)
            || ($error instanceof WireError && in_array($error->errorCode, ['tariff_feature_disabled', 'seat_frozen_over_quota'], true));
    }
}
