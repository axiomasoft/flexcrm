<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Sales\Domain\Problems;

use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Problem\ProblemCategory;

/**
 * Golden static factory producing canonical Ring 0 DomainProblem instances (`<domain>.<snake_reason>`).
 * Replaces local `CrmProblem` class.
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
        );
    }

    public static function versionConflict(string $dealId, int $expectedVersion): DomainProblem
    {
        return new DomainProblem(
            category: ProblemCategory::Conflict,
            errorCode: 'sales.deal_version_conflict',
            detail: 'Deal was modified concurrently; reload and retry.',
            context: ['deal_id' => $dealId, 'expected_version' => $expectedVersion],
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
        );
    }
}
