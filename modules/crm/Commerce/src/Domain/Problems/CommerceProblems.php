<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Commerce\Domain\Problems;

use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Problem\ProblemCategory;

/**
 * Static factory producing canonical Ring 0 DomainProblem instances (`commerce.<snake_reason>`).
 * Replaces `TenantCommerceException` and `CommercePersistenceProblem`.
 */
final class CommerceProblems
{
    public static function denied(string $detail = 'The commerce operation is not permitted.'): DomainProblem
    {
        return new DomainProblem(
            category: ProblemCategory::Authorization,
            errorCode: 'commerce.denied',
            detail: $detail,
            legacyCode: 'authorization_denied',
        );
    }

    public static function missing(string $detail = 'The commerce resource was not found.'): DomainProblem
    {
        return new DomainProblem(
            category: ProblemCategory::NotFound,
            errorCode: 'commerce.missing',
            detail: $detail,
            legacyCode: 'resource_not_found',
        );
    }

    public static function invalid(string $detail = 'The commerce request is invalid.'): DomainProblem
    {
        return new DomainProblem(
            category: ProblemCategory::Validation,
            errorCode: 'commerce.invalid',
            detail: $detail,
            legacyCode: 'validation_failed',
        );
    }

    public static function conflict(string $detail = 'Commerce state conflict.'): DomainProblem
    {
        return new DomainProblem(
            category: ProblemCategory::Conflict,
            errorCode: 'commerce.conflict',
            detail: $detail,
            legacyCode: 'commerce_state_conflict',
        );
    }

    public static function persistenceFailure(string $detail = 'Commerce persistence operation failed.'): DomainProblem
    {
        return new DomainProblem(
            category: ProblemCategory::Conflict,
            errorCode: 'commerce.persistence_failure',
            detail: $detail,
            legacyCode: 'commerce_persistence_failure',
        );
    }

    public static function fromCode(string $code, int $status = 422, ?string $detail = null): DomainProblem
    {
        $normalized = strtolower(trim($code));
        $reason = str_starts_with($normalized, 'commerce.') ? substr($normalized, 9) : str_replace('.', '_', $normalized);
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
            errorCode: 'commerce.'.$reason,
            detail: $detail ?? ucfirst(str_replace('_', ' ', $reason)).'.',
            httpStatusOverride: $status !== $category->defaultHttpStatus() ? $status : null,
            legacyCode: $code,
        );
    }
}
