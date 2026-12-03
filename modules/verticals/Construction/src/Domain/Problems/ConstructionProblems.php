<?php

declare(strict_types=1);

namespace FlexCrm\Verticals\Construction\Domain\Problems;

use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Problem\ProblemCategory;

/**
 * Static factory producing canonical Ring 0 DomainProblem instances (`construction.<snake_reason>`).
 * Replaces `ConstructionProblem`.
 */
final class ConstructionProblems
{
    public static function databaseProblem(string $state, string $message): DomainProblem
    {
        if ($state === '23514' && preg_match('/\bCNS_(?:OVERBILLING_LIMIT_EXCEEDED|CHANGE_ORDER_REQUIRED|CHANGE_ORDER_NOT_APPROVED)\b/', $message)) {
            return new DomainProblem(
                category: ProblemCategory::Conflict,
                errorCode: 'construction.overbilling_limit_exceeded',
                detail: 'Construction act exceeds approved estimate or change order headroom.',
                legacyCode: 'cns_overbilling_limit_exceeded',
            );
        }
        if ($state === '55000' && str_contains($message, 'CNS_LEGAL_HOLD_402FZ')) {
            return new DomainProblem(
                category: ProblemCategory::Conflict,
                errorCode: 'construction.legal_hold_402fz',
                detail: 'Construction act is locked under statutory retention hold (402-FZ).',
                httpStatusOverride: 423,
                legacyCode: 'cns_legal_hold_402fz',
            );
        }

        return match ($state) {
            '42501' => self::fromCode('construction_access_denied', 403),
            '55000', '23505' => self::fromCode('construction_state_conflict', 409),
            '23502', '23503', '23514', '22003' => self::fromCode('construction_invalid_record', 422),
            default => self::fromCode('construction_unavailable', 503),
        };
    }

    public static function fromCode(string $code, int $status = 422, ?string $detail = null): DomainProblem
    {
        $normalized = strtolower(trim($code));
        $reason = str_starts_with($normalized, 'construction.')
            ? substr($normalized, 13)
            : str_replace(['.', '-'], '_', $normalized);
        if (str_starts_with($reason, 'construction_')) {
            $reason = substr($reason, 13);
        }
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
            errorCode: 'construction.'.$reason,
            detail: $detail ?? ucfirst(str_replace('_', ' ', $reason)).'.',
            httpStatusOverride: $status !== $category->defaultHttpStatus() ? $status : null,
            legacyCode: $code,
        );
    }
}
