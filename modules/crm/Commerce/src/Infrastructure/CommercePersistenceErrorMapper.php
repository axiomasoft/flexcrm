<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Commerce\Infrastructure;

use Commerz\Errors\CommerzException;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Wire\WireError;
use FlexCrm\Modules\Commerce\Domain\Problems\CommerceProblems;
use Illuminate\Database\QueryException;
use Throwable;

final class CommercePersistenceErrorMapper
{
    public static function map(Throwable $error): ?DomainProblem
    {
        if ($error instanceof WireError) {
            return CommerceProblems::fromCode($error->errorCode, $error->status, $error->getMessage());
        }
        if ($error instanceof CommerzException) {
            return match ($error->category()->value) {
                'not_found' => CommerceProblems::missing(),
                'validation', 'unsupported' => CommerceProblems::invalid(),
                'authentication', 'authorization' => CommerceProblems::denied(),
                default => CommerceProblems::conflict(),
            };
        }
        if ($error instanceof QueryException) {
            return match ($error->errorInfo[0] ?? null) {
                '42501' => CommerceProblems::denied(),
                '23503' => CommerceProblems::missing(),
                '23505', '23514', '23P01' => CommerceProblems::conflict(),
                '55P03', '40001', '40P01' => CommerceProblems::fromCode('command_in_progress', 409),
                '22001', '22003', '22P02' => CommerceProblems::invalid(),
                default => CommerceProblems::fromCode('commerce_unavailable', 503),
            };
        }

        return null;
    }
}
