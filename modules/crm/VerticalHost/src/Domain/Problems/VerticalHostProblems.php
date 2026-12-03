<?php

declare(strict_types=1);

namespace FlexCrm\Modules\VerticalHost\Domain\Problems;

use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Problem\ProblemCategory;

/**
 * Static factory producing canonical Ring 0 DomainProblem instances (`vertical_host.<snake_reason>`).
 * Replaces `VerticalPurgeHoldException` and `VerticalProblem`.
 */
final class VerticalHostProblems
{
    public static function purgeHoldActive(string $detail = 'Vertical data is protected by an active legal hold.'): DomainProblem
    {
        return new DomainProblem(
            category: ProblemCategory::Conflict,
            errorCode: 'vertical_host.purge_hold_active',
            detail: $detail,
            httpStatusOverride: 423,
            legacyCode: 'vertical_legal_hold',
        );
    }

    public static function fromCode(string $code, int $status = 422, ?string $detail = null): DomainProblem
    {
        $normalized = strtolower(trim($code));
        $reason = str_starts_with($normalized, 'vertical_host.')
            ? substr($normalized, 14)
            : str_replace('.', '_', $normalized);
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

        return new DomainProblem(
            category: $category,
            errorCode: 'vertical_host.'.$reason,
            detail: $detail ?? ucfirst(str_replace('_', ' ', $reason)).'.',
            httpStatusOverride: $status !== $category->defaultHttpStatus() ? $status : null,
            legacyCode: $code,
        );
    }
}
