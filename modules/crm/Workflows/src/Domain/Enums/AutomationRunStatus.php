<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Workflows\Domain\Enums;

/**
 * Lifecycle status of an ECA automation run in `workflows.automation_runs`.
 */
enum AutomationRunStatus: string
{
    case Queued = 'queued';
    case WaitingWakeup = 'waiting_wakeup';
    case WaitingHitl = 'waiting_hitl';
    case WaitingCallback = 'waiting_callback';
    case Running = 'running';
    case Succeeded = 'succeeded';
    case PartialFailure = 'partial_failure';
    case Failed = 'failed';
    case CancelledStageExit = 'cancelled_stage_exit';
    case CancelledConditionDrift = 'cancelled_condition_drift';
    case HaltedLoop = 'halted_loop';
    case HaltedMaxDepth = 'halted_max_depth';
    case ThrottledQuota = 'throttled_quota';

    #[\NoDiscard]
    public function isTerminal(): bool
    {
        return match ($this) {
            self::Succeeded,
            self::PartialFailure,
            self::Failed,
            self::CancelledStageExit,
            self::CancelledConditionDrift,
            self::HaltedLoop,
            self::HaltedMaxDepth => true,
            default => false,
        };
    }
}
