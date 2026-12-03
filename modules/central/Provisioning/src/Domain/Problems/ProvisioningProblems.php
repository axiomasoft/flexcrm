<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Provisioning\Domain\Problems;

use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Problem\ProblemCategory;

/**
 * Static factory producing canonical Ring 0 DomainProblem instances (`provisioning.<snake_reason>`).
 * Replaces `ProvisioningProblem` and `ActivatedDatabaseDropForbiddenException`.
 */
final class ProvisioningProblems
{
    public static function fromCode(
        string $code,
        int $status,
        string $detail,
        bool $retryable = false,
        ?int $retryAfter = null,
    ): DomainProblem {
        $normalized = strtolower(trim($code));
        $reason = str_starts_with($normalized, 'provisioning.') ? substr($normalized, strlen('provisioning.')) : $normalized;
        if (preg_match('/\A[a-z][a-z0-9_]{1,63}\z/', $reason) !== 1) {
            $reason = 'request_failed';
        }

        $category = match ($status) {
            401 => ProblemCategory::Authentication,
            403 => ProblemCategory::Authorization,
            404 => ProblemCategory::NotFound,
            409 => ProblemCategory::Conflict,
            412 => ProblemCategory::PreconditionFailed,
            429 => ProblemCategory::RateLimited,
            503 => ProblemCategory::Unavailable,
            504 => ProblemCategory::Timeout,
            default => $status >= 500 ? ProblemCategory::Internal : ProblemCategory::Validation,
        };

        return new DomainProblem(
            category: $category,
            errorCode: 'provisioning.'.$reason,
            detail: $detail,
            retryable: $retryable,
            httpStatusOverride: $status !== $category->defaultHttpStatus() ? $status : null,
            legacyCode: $code,
            retryAfterSeconds: $retryAfter,
        );
    }

    public static function activatedDatabaseDropForbidden(
        string $detail = 'Account is ineligible for unactivated database compensation.',
    ): DomainProblem {
        return new DomainProblem(
            category: ProblemCategory::Conflict,
            errorCode: 'provisioning.activated_database_drop_forbidden',
            detail: $detail,
            legacyCode: 'activated_database_drop_forbidden',
        );
    }

    public static function invalidSignature(): DomainProblem
    {
        return self::fromCode('invalid_signature', 401, 'Invalid or expired provisioning signature.');
    }

    public static function unavailable(): DomainProblem
    {
        return self::fromCode('provisioning_unavailable', 503, 'Provisioning is temporarily unavailable.', true, 1);
    }

    public static function admissionTimeout(): DomainProblem
    {
        return self::fromCode('provisioning_admission_timeout', 503, 'Provisioning admission reached its time limit.', true, 1);
    }
}
