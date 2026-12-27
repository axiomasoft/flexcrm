<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Workflows\Application\Actions;

use DateTimeImmutable;
use FlexChassis\Kernel\Identifiers\UuidV7;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Problem\ProblemCategory;
use FlexCrm\Modules\Workflows\Application\Services\AutomationAntiLoopService;
use FlexCrm\Modules\Workflows\Application\Services\RobotRegistryService;
use FlexCrm\Modules\Workflows\Application\Services\TwoPhaseConditionEvaluator;
use FlexCrm\Modules\Workflows\Domain\Contracts\AutomationRuleRepository;
use FlexCrm\Modules\Workflows\Domain\Contracts\AutomationRunRepository;
use FlexCrm\Modules\Workflows\Domain\Contracts\EntityStageController;
use FlexCrm\Modules\Workflows\Domain\Contracts\WakeupScheduler;
use FlexCrm\Modules\Workflows\Domain\Entities\AutomationRule;
use FlexCrm\Modules\Workflows\Domain\Entities\AutomationRun;
use FlexCrm\Modules\Workflows\Domain\Enums\AutomationRuleKind;
use FlexCrm\Modules\Workflows\Domain\Enums\AutomationRunStatus;
use FlexCrm\Modules\Workflows\Domain\ValueObjects\CausationEnvelope;
use FlexCrm\Sdk\Operations\OperationContext;

final readonly class DispatchAutomationEventInput
{
    /**
     * @param list<string> $changedFields
     * @param array<string, mixed> $snapshot
     */
    public function __construct(
        public string $entityType,
        public string $entityRef,
        public string $triggerEvent,
        public ?string $boardId = null,
        public ?string $stageId = null,
        public ?string $stageTransitionId = null,
        public ?string $correlationId = null,
        public ?string $causationId = null,
        public int $causationDepth = 0,
        public ?string $idempotencyKey = null,
        public array $changedFields = [],
        public array $snapshot = [],
        public ?int $nowEpochSeconds = null,
    ) {}
}

final readonly class DispatchedRuleOutcome
{
    public function __construct(
        public string $ruleId,
        public ?string $runId,
        public string $status,
        public string $reason,
    ) {}
}

final readonly class DispatchAutomationEventOutput
{
    /**
     * @param list<DispatchedRuleOutcome> $outcomes
     */
    public function __construct(
        public array $outcomes,
    ) {}
}

/**
 * Internal Outbox consumer dispatching `core.entity.*`, `sales.*`, `tasks.*`,
 * and `workflows.execution.completed.v1` into `Automation`.
 *
 * Inbound financial notifications (`aifina.payment.*`, `aifina.invoice.*`,
 * `aifina.reconciliation.*`, `payment-settled`, `invoice-created`) are blocked
 * before rule lookup so notifications never trigger settlement or stage changes.
 */
final readonly class DispatchAutomationEventAction
{
    /** @var list<string> */
    private const array BLOCKED_FINANCIAL_NOTIFICATION_EVENTS = [
        'aifina.payment.reconciled.v1',
        'payment-settled',
        'invoice-created',
    ];

    /** @var list<string> */
    private const array BLOCKED_FINANCIAL_NOTIFICATION_PREFIXES = [
        'aifina.payment.',
        'aifina.invoice.',
        'aifina.reconciliation.',
    ];

    /** @var list<string> */
    private const array BLOCKED_FINANCIAL_SIGNAL_SOURCES = [
        'signal_refresh_only',
        'aifina_webhook',
    ];

    public function __construct(
        private AutomationRuleRepository $rules,
        private AutomationRunRepository $runs,
        private TwoPhaseConditionEvaluator $evaluator,
        private AutomationAntiLoopService $antiLoop,
        private RobotRegistryService $robots,
        private ?EntityStageController $stageController = null,
        private ?WakeupScheduler $wakeupScheduler = null,
        private bool $requireConfiguredEffects = false,
    ) {}

    #[\NoDiscard]
    public function execute(DispatchAutomationEventInput $input, OperationContext $ctx): DispatchAutomationEventOutput
    {
        $companyId = $ctx->activeCompanyId?->value ?? throw new DomainProblem(
            category: ProblemCategory::Authorization,
            errorCode: 'workflows.active_company_required',
            detail: 'Active company context is required.',
        );

        $entityRef = CausationEnvelope::assertEntityRef($input->entityRef);
        if ($this->isFinancialNotificationSignal($input)) {
            return new DispatchAutomationEventOutput([]);
        }

        $envelope = new CausationEnvelope(
            correlationId: $input->correlationId ?? $ctx->operationId->value,
            causationId: $input->causationId ?? $ctx->operationId->value,
            rawDepth: $input->causationDepth,
        );

        $matchingRules = $this->rules->findActiveForTrigger(
            companyId: $companyId,
            entityType: $input->entityType,
            triggerEvent: $input->triggerEvent,
            boardId: $input->boardId,
            stageId: $input->stageId,
        );

        $outcomes = [];
        foreach ($matchingRules as $rule) {
            if (! $this->matchesWatchedFields($rule, $input)) {
                continue;
            }

            $phase1 = $this->evaluator->evaluatePhaseOne($rule->conditionsAst, $input->snapshot);
            if (! $phase1['matched']) {
                continue;
            }

            $needsWakeup = $this->shouldDeferToWakeup($rule, $input);
            if ($this->requireConfiguredEffects) {
                $this->assertEffectsAvailable($rule, $needsWakeup);
            }

            $runId = UuidV7::generate();
            $idempotencyKey = $input->idempotencyKey ?? ($envelope->correlationId.':'.$rule->id.':'.$entityRef);
            $candidate = new AutomationRun(
                id: $runId,
                accountId: $ctx->accountId->value,
                companyId: $companyId,
                ruleId: $rule->id,
                entityRef: $entityRef,
                boardId: $input->boardId,
                stageIdAtStart: $input->stageId,
                stageTransitionId: $input->stageTransitionId,
                correlationId: $envelope->correlationId,
                causationId: $envelope->causationId,
                causationDepth: min(CausationEnvelope::MAX_CHAIN_DEPTH, $envelope->depth),
                idempotencyKey: $idempotencyKey,
                status: AutomationRunStatus::Queued,
                triggerSnapshot: $input->snapshot,
            );

            $admit = $this->antiLoop->admit($rule, $candidate, $envelope, $input->nowEpochSeconds);
            if (! $admit['admitted'] || $admit['run'] === null) {
                $outcomes[] = new DispatchedRuleOutcome(
                    ruleId: $rule->id,
                    runId: $admit['run']?->id,
                    status: $admit['status']->value,
                    reason: $admit['reason'],
                );
                continue;
            }

            $run = $admit['run'];
            if ($needsWakeup) {
                $wakeupId = $this->scheduleWakeup($rule, $run, $ctx);
                $this->runs->updateStatus(
                    companyId: $run->companyId,
                    runId: $run->id,
                    status: AutomationRunStatus::WaitingWakeup,
                    wakeupId: $wakeupId,
                );
                $outcomes[] = new DispatchedRuleOutcome($rule->id, $run->id, AutomationRunStatus::WaitingWakeup->value, 'scheduled_wakeup');
                continue;
            }

            $finalStatus = $this->robots->executeRunFromStep(
                rule: $rule,
                run: $run,
                startStepIdx: 0,
                runs: $this->runs,
                antiLoop: $this->antiLoop,
                stageController: $this->stageController,
                envelope: $envelope,
                ctx: $ctx,
            );
            $outcomes[] = new DispatchedRuleOutcome($rule->id, $run->id, $finalStatus->value, 'executed');
        }

        return new DispatchAutomationEventOutput($outcomes);
    }

    /** Check wiring before reserving a run so a repaired worker can retry the delivery. */
    private function assertEffectsAvailable(AutomationRule $rule, bool $needsWakeup): void
    {
        if ($needsWakeup) {
            if ($this->wakeupScheduler === null) {
                throw new DomainProblem(ProblemCategory::Unavailable, 'workflows.wakeup_unavailable', 'The automation wakeup scheduler is unavailable.');
            }
            return;
        }
        if ($rule->ruleKind === AutomationRuleKind::StageTrigger) {
            if ($rule->stageId !== null && $this->stageController === null) {
                throw new DomainProblem(ProblemCategory::Unavailable, 'workflows.stage_controller_unavailable', 'The automation stage controller is unavailable.');
            }
            return;
        }
        foreach ($rule->actionsSpec as $step) {
            $this->robots->assertRegistered((string) ($step['robot_code'] ?? ''));
        }
    }

    private function matchesWatchedFields(AutomationRule $rule, DispatchAutomationEventInput $input): bool
    {
        if ($input->triggerEvent !== 'field_changed' || $rule->watchedFields === []) {
            return true;
        }

        return array_intersect($rule->watchedFields, $input->changedFields) !== [];
    }

    private function shouldDeferToWakeup(AutomationRule $rule, DispatchAutomationEventInput $input): bool
    {
        if ($input->triggerEvent === 'schedule_before_deadline') {
            return true;
        }

        return ($rule->delaySpec['mode'] ?? 'immediate') === 'delay'
            && ((int) ($rule->delaySpec['delay_seconds'] ?? 0)) > 0;
    }

    private function scheduleWakeup(AutomationRule $rule, AutomationRun $run, OperationContext $ctx): string
    {
        $delaySec = max(1, (int) ($rule->delaySpec['delay_seconds'] ?? 60));
        $fireAt = isset($rule->delaySpec['fire_at_iso']) && is_string($rule->delaySpec['fire_at_iso'])
            ? new DateTimeImmutable($rule->delaySpec['fire_at_iso'])
            : new DateTimeImmutable('+'.(string) $delaySec.' seconds');
        $dedupeKey = sprintf('rule:%s:ent:%s', $rule->id, $run->entityRef);

        if ($this->wakeupScheduler === null) {
            return UuidV7::generate();
        }

        return $this->wakeupScheduler->schedule(
            companyId: $run->companyId,
            entityRef: $run->entityRef,
            wakeupType: 'automation.delayed_resume',
            dedupeKey: $dedupeKey,
            fireAtUtc: $fireAt,
            payload: ['run_id' => $run->id, 'rule_id' => $rule->id],
            ctx: $ctx,
        );
    }

    private function isFinancialNotificationSignal(DispatchAutomationEventInput $input): bool
    {
        if (self::isBlockedFinancialEventName($input->triggerEvent)) {
            return true;
        }

        $snapshotEventType = $input->snapshot['event_type'] ?? null;
        if (is_string($snapshotEventType) && self::isBlockedFinancialEventName($snapshotEventType)) {
            return true;
        }

        $snapshotSource = $input->snapshot['source'] ?? null;
        if (is_string($snapshotSource)) {
            $normalizedSource = strtolower(trim($snapshotSource));
            if (in_array($normalizedSource, self::BLOCKED_FINANCIAL_SIGNAL_SOURCES, true)) {
                return true;
            }
        }

        return false;
    }

    private static function isBlockedFinancialEventName(string $eventName): bool
    {
        $normalized = strtolower(trim($eventName));
        if ($normalized === '') {
            return false;
        }

        if (in_array($normalized, self::BLOCKED_FINANCIAL_NOTIFICATION_EVENTS, true)) {
            return true;
        }

        foreach (self::BLOCKED_FINANCIAL_NOTIFICATION_PREFIXES as $prefix) {
            if (str_starts_with($normalized, $prefix)) {
                return true;
            }
        }

        return false;
    }
}
