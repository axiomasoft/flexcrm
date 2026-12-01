<?php

declare(strict_types=1);

namespace FlexCrm\Modules\TenantCommerce\Infrastructure;

use Commerz\Errors\CommerzException;
use FlexChassis\Wire\WireError;
use FlexCrm\Modules\TenantCommerce\Domain\TenantCommerceException;
use Illuminate\Database\QueryException;
use Throwable;

final class CommercePersistenceProblem
{
    public static function map(Throwable $error): ?TenantCommerceException
    {
        if ($error instanceof WireError) {
            return new TenantCommerceException($error->errorCode, $error->status);
        }
        if ($error instanceof CommerzException) {
            return match ($error->category()->value) {
                'not_found' => TenantCommerceException::missing(),
                'validation', 'unsupported' => TenantCommerceException::invalid(),
                'authentication', 'authorization' => TenantCommerceException::denied(),
                default => TenantCommerceException::conflict(),
            };
        }
        if ($error instanceof QueryException) {
            return match ($error->errorInfo[0] ?? null) {
                '42501' => TenantCommerceException::denied(),
                '23503' => TenantCommerceException::missing(),
                '23505', '23514', '23P01' => TenantCommerceException::conflict(),
                '55P03', '40001', '40P01' => new TenantCommerceException('command_in_progress', 409),
                '22001', '22003', '22P02' => TenantCommerceException::invalid(),
                default => new TenantCommerceException('commerce_unavailable', 503),
            };
        }

        return null;
    }
}
