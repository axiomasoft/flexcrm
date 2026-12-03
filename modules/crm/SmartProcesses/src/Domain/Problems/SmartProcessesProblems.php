<?php

declare(strict_types=1);

namespace FlexCrm\Modules\SmartProcesses\Domain\Problems;

use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Problem\ProblemCategory;

/**
 * Static factory producing canonical Ring 0 DomainProblem instances (`smart_process.<snake_reason>`).
 * Replaces `SmartProcessProblem`.
 */
final class SmartProcessesProblems
{
    public static function fromCode(string $code, int $status = 422, ?string $detail = null): DomainProblem
    {
        $normalized = strtolower(trim($code));
        $normalized = str_starts_with($normalized, 'smart_process.') ? substr($normalized, 14) : $normalized;
        $reason = str_starts_with($normalized, 'sp_') ? substr($normalized, 3) : $normalized;
        if (preg_match('/\A[a-z][a-z0-9_]{1,63}\z/', $reason) !== 1) {
            $reason = 'invalid_record';
        }
        $category = match ($status) {
            401 => ProblemCategory::Authentication,
            403 => ProblemCategory::Authorization,
            404 => ProblemCategory::NotFound,
            409 => ProblemCategory::Conflict,
            412 => ProblemCategory::PreconditionFailed,
            402 => ProblemCategory::EntitlementRequired,
            429 => ProblemCategory::RateLimited,
            503 => ProblemCategory::Unavailable,
            default => $status >= 500 ? ProblemCategory::Internal : ProblemCategory::Validation,
        };

        return new DomainProblem(
            category: $category,
            errorCode: 'smart_process.'.$reason,
            detail: $detail ?? ucfirst(str_replace('_', ' ', $reason)).'.',
            httpStatusOverride: $status !== $category->defaultHttpStatus() ? $status : null,
            legacyCode: $code,
        );
    }
}
