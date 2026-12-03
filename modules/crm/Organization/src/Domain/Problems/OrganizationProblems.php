<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Organization\Domain\Problems;

use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Problem\ProblemCategory;
use Throwable;

/**
 * Static factory producing canonical Ring 0 DomainProblem instances (`org.<snake_reason>`).
 * Replaces `OrgStructureException`, `OrgConcurrencyException`, `OrgHierarchyCycleException`,
 * `OrgNotFoundException`, `OrgValidationException`, `HttpProblemException`, and `OrgProblem`.
 */
final class OrganizationProblems
{
    public static function concurrencyConflict(
        string $detail = 'Concurrent org tree operation in progress.',
        ?Throwable $previous = null,
    ): DomainProblem {
        return new DomainProblem(
            category: ProblemCategory::Conflict,
            errorCode: 'org.concurrency_conflict',
            detail: $detail,
            retryable: true,
            legacyCode: 'command_in_progress',
            retryAfterSeconds: 1,
            previous: $previous,
        );
    }

    public static function hierarchyCycle(
        string $detail = 'Cannot move a hierarchy node beneath its own subtree.',
        ?Throwable $previous = null,
    ): DomainProblem {
        return new DomainProblem(
            category: ProblemCategory::Validation,
            errorCode: 'org.hierarchy_cycle',
            detail: $detail,
            legacyCode: 'cycle_detected',
            previous: $previous,
        );
    }

    public static function nodeNotFound(
        string $detail = 'Organization record not found.',
        ?Throwable $previous = null,
    ): DomainProblem {
        return new DomainProblem(
            category: ProblemCategory::NotFound,
            errorCode: 'org.node_not_found',
            detail: $detail,
            legacyCode: 'not_found',
            previous: $previous,
        );
    }

    public static function validationFailed(
        string $detail = 'Organization validation failed.',
        string $legacyCode = 'validation_failed',
        ?Throwable $previous = null,
    ): DomainProblem {
        return new DomainProblem(
            category: ProblemCategory::Validation,
            errorCode: 'org.validation_failed',
            detail: $detail,
            legacyCode: $legacyCode,
            previous: $previous,
        );
    }

    public static function fromCode(
        string $code,
        int $status = 422,
        bool $retryable = false,
        ?string $detail = null,
        ?Throwable $previous = null,
    ): DomainProblem {
        $normalized = strtolower(trim($code));
        $normalized = str_starts_with($normalized, 'org.') ? substr($normalized, 4) : str_replace('.', '_', $normalized);
        if (preg_match('/\A[a-z][a-z0-9_]{1,63}\z/', $normalized) !== 1) {
            $normalized = 'request_failed';
        }
        $category = match ($status) {
            401 => ProblemCategory::Authentication,
            402 => ProblemCategory::EntitlementRequired,
            403 => ProblemCategory::Authorization,
            404, 410 => ProblemCategory::NotFound,
            409 => ProblemCategory::Conflict,
            412 => ProblemCategory::PreconditionFailed,
            429 => ProblemCategory::RateLimited,
            503 => ProblemCategory::Unavailable,
            default => $status >= 500 ? ProblemCategory::Internal : ProblemCategory::Validation,
        };

        return new DomainProblem(
            category: $category,
            errorCode: 'org.'.$normalized,
            detail: $detail ?? ucfirst(str_replace('_', ' ', $normalized)).'.',
            retryable: $retryable,
            httpStatusOverride: $status !== $category->defaultHttpStatus() ? $status : null,
            legacyCode: $code,
            retryAfterSeconds: $normalized === 'command_in_progress' ? 1 : null,
            previous: $previous,
        );
    }
}
