<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Workflows\Domain\Enums;

/**
 * Outcome state of a single robot step execution in `workflows.automation_step_logs`.
 */
enum StepOutcomeState: string
{
    case Succeeded = 'succeeded';
    case Failed = 'failed';
    case SkippedCondition = 'skipped_condition';
    case SkippedBudgetExceeded = 'skipped_budget_exceeded';
    case WaitingHitl = 'waiting_hitl';
    case WaitingCallback = 'waiting_callback';
    case RejectedByHitl = 'rejected_by_hitl';
    case RevokedApp = 'revoked_app';
}
