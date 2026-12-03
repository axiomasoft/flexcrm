<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Collab\Domain\Problems;

use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Problem\ProblemCategory;

final class CollabProblems
{
    public static function fromCode(
        string $code,
        int $status = 422,
        bool $retryable = false,
        ?string $detail = null,
    ): DomainProblem {
        $normalized = strtolower(trim($code));
        $reason = str_starts_with($normalized, 'collab.')
            ? substr($normalized, 7)
            : str_replace(['.', '-'], '_', $normalized);
        if (preg_match('/\A[a-z][a-z0-9_]{1,63}\z/', $reason) !== 1) {
            $reason = 'request_failed';
        }

        $category = match ($status) {
            401 => ProblemCategory::Authentication,
            402 => ProblemCategory::EntitlementRequired,
            403 => ProblemCategory::Authorization,
            404 => ProblemCategory::NotFound,
            409, 423 => ProblemCategory::Conflict,
            412 => ProblemCategory::PreconditionFailed,
            429 => ProblemCategory::RateLimited,
            503 => ProblemCategory::Unavailable,
            default => $status >= 500 ? ProblemCategory::Internal : ProblemCategory::Validation,
        };

        $resolvedDetail = $detail ?? ucfirst(str_replace('_', ' ', $reason)).'.';

        return new DomainProblem(
            category: $category,
            errorCode: 'collab.'.$reason,
            detail: $resolvedDetail,
            retryable: $retryable || $status === 503,
            httpStatusOverride: $status !== $category->defaultHttpStatus() ? $status : null,
            legacyCode: $code,
        );
    }

    public static function validation(string $detail): DomainProblem
    {
        return new DomainProblem(
            category: ProblemCategory::Validation,
            errorCode: 'protocol.validation_failed',
            detail: $detail,
            retryable: false,
            httpStatusOverride: 422,
        );
    }
}
