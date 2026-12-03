<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Sales\Domain\Problems;

use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Problem\ProblemCategory;

/**
 * Golden static factory producing canonical Ring 0 DomainProblem instances (`sales.<snake_reason>`).
 * Replaces `CrmProblem`.
 */
final class SalesProblems
{
    public static function dealNotFound(string $dealId): DomainProblem
    {
        return new DomainProblem(
            category: ProblemCategory::NotFound,
            errorCode: 'sales.deal_not_found',
            detail: 'Requested deal does not exist or is not visible in the active scope.',
            context: ['deal_id' => $dealId],
            legacyCode: 'resource_not_found',
        );
    }

    public static function versionConflict(string $dealId, int $expectedVersion): DomainProblem
    {
        return new DomainProblem(
            category: ProblemCategory::Conflict,
            errorCode: 'sales.deal_version_conflict',
            detail: 'Deal was modified concurrently; reload and retry.',
            context: ['deal_id' => $dealId, 'expected_version' => $expectedVersion],
            legacyCode: 'stale_version',
        );
    }

    public static function stageGateFailed(string $dealId, string $targetStageId, string $missingGate): DomainProblem
    {
        return new DomainProblem(
            category: ProblemCategory::Validation,
            errorCode: 'sales.deal_stage_gate_failed',
            detail: 'Deal cannot enter target stage until mandatory stage gate is satisfied.',
            context: [
                'deal_id' => $dealId,
                'target_stage_id' => $targetStageId,
                'missing_gate' => $missingGate,
            ],
            legacyCode: 'stage_gate_invalid',
        );
    }

    public static function invalidInput(string $detail = 'Invalid CRM record input.'): DomainProblem
    {
        return new DomainProblem(
            category: ProblemCategory::Validation,
            errorCode: 'sales.validation_failed',
            detail: $detail,
            legacyCode: 'validation_failed',
        );
    }

    public static function fromCode(
        string $code,
        int $status = 422,
        string $detail = 'CRM operation failed.',
        bool $retryable = false,
    ): DomainProblem {
        $normalized = strtolower(trim($code));
        $reason = str_starts_with($normalized, 'sales.') ? substr($normalized, 6) : str_replace('.', '_', $normalized);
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
            errorCode: 'sales.'.$reason,
            detail: $detail,
            retryable: $retryable,
            httpStatusOverride: $status !== $category->defaultHttpStatus() ? $status : null,
            legacyCode: $code,
        );
    }
}
