<?php

declare(strict_types=1);

namespace FlexCrm\Modules\DocumentVault\Domain\Problems;

use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Problem\ProblemCategory;
use FlexCrm\Modules\DocumentVault\Domain\Upload\UploadRefusal;

/**
 * Static factory producing canonical Ring 0 DomainProblem instances (`files.<snake_reason>`).
 * Replaces `FilesProblem`, `RenderVaultProblem`, `RenderLegalHoldMoveProblem`, and `RenderFilesProblem`.
 */
final class DocumentVaultProblems
{
    public static function legalHoldLocked(
        string $detail = 'An active statutory retention hold blocks this operation.',
    ): DomainProblem {
        return new DomainProblem(
            category: ProblemCategory::Conflict,
            errorCode: 'files.blocked_by_legal_hold',
            detail: $detail,
            httpStatusOverride: 423,
            legacyCode: 'legal_hold_active',
        );
    }

    public static function fromUploadRefusal(UploadRefusal $failure): DomainProblem
    {
        return self::fromCode($failure->problem, $failure->status, $failure->retryable);
    }

    public static function fromCode(
        string $code,
        int $status = 422,
        bool $retryable = false,
        ?string $detail = null,
    ): DomainProblem {
        $normalized = strtolower(trim($code));
        $reason = str_starts_with($normalized, 'files.')
            ? substr($normalized, 6)
            : str_replace(['.', '-'], '_', $normalized);
        if (preg_match('/\A[a-z][a-z0-9_]{1,63}\z/', $reason) !== 1) {
            $reason = 'request_failed';
        }

        if ($reason === 'legal_hold_active') {
            return self::legalHoldLocked($detail ?? 'An active statutory retention hold blocks this operation.');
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

        $resolvedDetail = $detail ?? match ($reason) {
            'validation_failed' => 'One or more request parameters failed validation.',
            'wire_unavailable' => 'Verified Files Wire admission is unavailable.',
            default => ucfirst(str_replace('_', ' ', $reason)).'.',
        };

        return new DomainProblem(
            category: $category,
            errorCode: 'files.'.$reason,
            detail: $resolvedDetail,
            retryable: $retryable || $status === 503,
            httpStatusOverride: $status !== $category->defaultHttpStatus() ? $status : null,
            legacyCode: $code,
        );
    }
}
