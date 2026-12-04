<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Workflows\Application\Services;

use Closure;
use FlexCrm\Modules\Workflows\Domain\Contracts\AutomationRuleRepository;
use FlexCrm\Modules\Workflows\Domain\Contracts\AutomationRunRepository;
use FlexCrm\Modules\Workflows\Domain\Entities\AutomationRule;
use FlexCrm\Modules\Workflows\Domain\Entities\AutomationRun;
use FlexCrm\Modules\Workflows\Domain\Enums\AutomationRunStatus;
use FlexCrm\Modules\Workflows\Domain\ValueObjects\CausationEnvelope;
use FlexCrm\Modules\Workflows\Infrastructure\Automation\RedisEntitySlidingWindow;
use FlexCrm\Modules\Workflows\Infrastructure\Automation\TarifflerQuotaPacer;

/**
 * Coordinates all 5 anti-loop barriers protecting `Automation` against loop bombs:
 * 1. `CausationEnvelope` (`causation_depth <= 8`)
 * 2. PG 19 unique indexes via `INSERT ... ON CONFLICT DO SELECT FOR SHARE`
 * 3. `RedisEntitySlidingWindow` (`> 20` runs per `60s` on `rl:auto:ent:{account_id}:{entity_ref}`)
 * 4. `TarifflerQuotaPacer` (burst throttling -> `throttled_quota` with jittered `Queue::route()`)
 * 5. Rule circuit breaker (`consecutive_failures >= failure_threshold` -> `circuit_open`)
 */
final readonly class AutomationAntiLoopService
{
    /**
     * @param (Closure(AutomationRule): void)|null $onCircuitOpened
     */
    public function __construct(
        private AutomationRunRepository $runs,
        private AutomationRuleRepository $rules,
        private RedisEntitySlidingWindow $slidingWindow,
        private TarifflerQuotaPacer $quotaPacer,
        private ?Closure $onCircuitOpened = null,
    ) {}

    /**
     * Evaluates Barriers 1–4 and atomically reserves an `AutomationRun` row if admitted.
     *
     * @return array{admitted: bool, status: AutomationRunStatus, run: ?AutomationRun, reason: string}
     */
    #[\NoDiscard]
    public function admit(
        AutomationRule $rule,
        AutomationRun $candidate,
        CausationEnvelope $envelope,
        ?int $nowEpochSeconds = null,
    ): array {
        // Barrier 5 pre-check: circuit breaker already open
        if ($rule->status !== 'active') {
            return [
                'admitted' => false,
                'status' => AutomationRunStatus::HaltedLoop,
                'run' => null,
                'reason' => sprintf('rule_status_%s', $rule->status),
            ];
        }

        // Barrier 1: causation depth <= 8 (rawDepth clamped to [0..9])
        if ($envelope->exceedsMaxDepth()) {
            return [
                'admitted' => false,
                'status' => AutomationRunStatus::HaltedMaxDepth,
                'run' => null,
                'reason' => 'halted_max_depth',
            ];
        }

        // Barrier 2: PG 19 unique indexes (uq_auto_runs_idempotency, uq_auto_runs_stage_transition, uq_auto_runs_correlation_antiloop)
        // Must execute BEFORE Barrier 3/4 so idempotent retries and duplicate correlation events do not consume window/quota capacity.
        $reserved = $this->runs->reserveRun($candidate);
        if (! $reserved['created']) {
            $conflictReason = $reserved['conflict_reason'] ?? 'idempotency';
            $status = $conflictReason === 'correlation_antiloop'
                ? AutomationRunStatus::HaltedLoop
                : $reserved['run']->status;

            return [
                'admitted' => false,
                'status' => $status,
                'run' => $reserved['run'],
                'reason' => $conflictReason,
            ];
        }

        // Barrier 3: Redis per-entity sliding window (>20 / 60s)
        if (! $this->slidingWindow->allow($candidate->accountId, $candidate->entityRef, $nowEpochSeconds)) {
            $this->runs->updateStatus(
                companyId: $candidate->companyId,
                runId: $reserved['run']->id,
                status: AutomationRunStatus::HaltedLoop,
                finishedAtIso: gmdate('Y-m-d\TH:i:s\Z'),
            );
            $reserved['run']->status = AutomationRunStatus::HaltedLoop;

            return [
                'admitted' => false,
                'status' => AutomationRunStatus::HaltedLoop,
                'run' => $reserved['run'],
                'reason' => 'sliding_window_exceeded',
            ];
        }

        // Barrier 4: Tariffler token-bucket quota pacer (bursts -> IntentWorker jitter)
        if (! $this->quotaPacer->consumeOrPace($candidate->accountId, $reserved['run']->id, $rule->id, $candidate->entityRef, $nowEpochSeconds)) {
            $this->runs->updateStatus(
                companyId: $candidate->companyId,
                runId: $reserved['run']->id,
                status: AutomationRunStatus::ThrottledQuota,
            );
            $reserved['run']->status = AutomationRunStatus::ThrottledQuota;

            return [
                'admitted' => false,
                'status' => AutomationRunStatus::ThrottledQuota,
                'run' => $reserved['run'],
                'reason' => 'throttled_quota',
            ];
        }

        return [
            'admitted' => true,
            'status' => AutomationRunStatus::Queued,
            'run' => $reserved['run'],
            'reason' => 'admitted',
        ];
    }

    /**
     * Barrier 5: increments consecutive failures and opens circuit at `failureThreshold` (default 10).
     */
    #[\NoDiscard]
    public function recordStepFailure(AutomationRule $rule): bool
    {
        $tripped = $rule->recordFailure();
        $this->rules->save($rule);

        if ($tripped && $this->onCircuitOpened !== null) {
            ($this->onCircuitOpened)($rule);
        }

        return $tripped;
    }

    public function recordStepSuccess(AutomationRule $rule): void
    {
        if ($rule->consecutiveFailures > 0) {
            $rule->resetFailures();
            $this->rules->save($rule);
        }
    }
}
