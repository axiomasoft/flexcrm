<?php

declare(strict_types=1);

namespace FlexCrm\Modules\DocumentTemplates\Domain\Problems;

use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Problem\ProblemCategory;

/**
 * Static factory producing canonical Ring 0 DomainProblem instances (`templates.<snake_reason>`).
 * Replaces `RenderProblem`.
 */
final class DocumentTemplatesProblems
{
    public static function fromCode(string $code, int $status = 422, ?string $detail = null): DomainProblem
    {
        $normalized = strtolower(trim($code));
        $reason = str_starts_with($normalized, 'templates.')
            ? substr($normalized, 10)
            : str_replace(['.', '-'], '_', $normalized);
        if (preg_match('/\A[a-z][a-z0-9_]{1,63}\z/', $reason) !== 1) {
            $reason = 'request_failed';
        }

        $category = match ($status) {
            401 => ProblemCategory::Authentication,
            402 => ProblemCategory::EntitlementRequired,
            403 => ProblemCategory::Authorization,
            404 => ProblemCategory::NotFound,
            409 => ProblemCategory::Conflict,
            412 => ProblemCategory::PreconditionFailed,
            429 => ProblemCategory::RateLimited,
            503 => ProblemCategory::Unavailable,
            default => $status >= 500 ? ProblemCategory::Internal : ProblemCategory::Validation,
        };

        $retryable = $status >= 500 || in_array($reason, ['render_admission_busy', 'render_storage_busy', 'render_lease_busy'], true);

        return new DomainProblem(
            category: $category,
            errorCode: 'templates.'.$reason,
            detail: $detail ?? ucfirst(str_replace('_', ' ', $reason)).' ('.$code.').',
            retryable: $retryable,
            httpStatusOverride: $status !== $category->defaultHttpStatus() ? $status : null,
            legacyCode: $code,
        );
    }
}
