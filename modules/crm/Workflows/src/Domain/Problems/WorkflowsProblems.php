<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Workflows\Domain\Problems;

use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Problem\ProblemCategory;

/**
 * Static factory producing canonical Ring 0 DomainProblem instances (`workflows.<snake_reason>`).
 * Replaces `WorkflowProblem`.
 */
final class WorkflowsProblems
{
    public static function fromCode(string $code, int $status = 422, ?string $detail = null): DomainProblem
    {
        $normalized = strtolower(trim($code));
        $normalized = str_starts_with($normalized, 'workflows.') ? substr($normalized, 10) : $normalized;
        $reason = str_starts_with($normalized, 'wfl_') ? substr($normalized, 4) : $normalized;
        if (preg_match('/\A[a-z][a-z0-9_]{1,63}\z/', $reason) !== 1) {
            $reason = 'invalid_workflow';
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
            errorCode: 'workflows.'.$reason,
            detail: $detail ?? ucfirst(str_replace('_', ' ', $reason)).'.',
            httpStatusOverride: $status !== $category->defaultHttpStatus() ? $status : null,
            legacyCode: $code,
        );
    }
}
