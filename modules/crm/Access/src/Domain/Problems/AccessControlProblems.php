<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Access\Domain\Problems;

use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Problem\ProblemCategory;

/**
 * Static factory producing canonical Ring 0 DomainProblem instances (`access.<snake_reason>`).
 * Replaces `AuthorityInOpenTransactionException` and boundary `HttpProblemException` calls in Access.
 */
final class AccessControlProblems
{
    public static function authorityInOpenTransaction(
        string $detail = 'Authority entry requires transaction level zero.',
    ): DomainProblem {
        return new DomainProblem(
            category: ProblemCategory::Internal,
            errorCode: 'access.authority_in_open_transaction',
            detail: $detail,
            legacyCode: 'authority_in_open_transaction',
        );
    }

    public static function fromCode(
        string $code,
        int $status = 403,
        ?string $detail = null,
        bool $retryable = false,
    ): DomainProblem {
        $normalized = strtolower(trim($code));
        $reason = str_starts_with($normalized, 'access.') ? substr($normalized, strlen('access.')) : $normalized;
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
            default => $status >= 500 ? ProblemCategory::Internal : ProblemCategory::Validation,
        };

        return new DomainProblem(
            category: $category,
            errorCode: 'access.'.$reason,
            detail: $detail ?? ucfirst(str_replace('_', ' ', $reason)).'.',
            retryable: $retryable,
            httpStatusOverride: $status !== $category->defaultHttpStatus() ? $status : null,
            legacyCode: $code,
        );
    }
}
