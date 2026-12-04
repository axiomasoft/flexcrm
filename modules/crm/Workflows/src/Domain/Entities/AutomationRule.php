<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Workflows\Domain\Entities;

use FlexCrm\Modules\Workflows\Domain\Enums\AutomationRuleKind;

/**
 * Stage automation rule (`workflows.automation_rules`).
 */
final class AutomationRule
{
    /**
     * @param list<string> $watchedFields
     * @param array<string, mixed> $conditionsAst
     * @param array<string, mixed> $delaySpec
     * @param list<array<string, mixed>> $actionsSpec
     */
    public function __construct(
        public readonly string $id,
        public readonly string $accountId,
        public readonly string $companyId,
        public string $name,
        public string $entityType,
        public ?string $boardId,
        public ?string $stageId,
        public int $priority,
        public AutomationRuleKind $ruleKind,
        public string $triggerEvent,
        public array $watchedFields = [],
        public array $conditionsAst = ['op' => 'always_true'],
        public bool $recheckAfterDelay = true,
        public bool $abortOnStageExit = true,
        public string $reentryPolicy = 'once_per_correlation',
        public array $delaySpec = ['mode' => 'immediate'],
        public array $actionsSpec = [],
        public int $maxAiCreditsPerRun = 0,
        public int $dailyAiCreditCap = 0,
        public int $failureThreshold = 10,
        public int $consecutiveFailures = 0,
        public string $status = 'active',
        public ?string $installedByAppId = null,
        public ?string $blueprintHash = null,
        public ?string $createdByUserId = null,
    ) {}

    #[\NoDiscard]
    public function shouldTripCircuitBreaker(): bool
    {
        return $this->consecutiveFailures >= $this->failureThreshold;
    }

    public function recordFailure(): bool
    {
        ++$this->consecutiveFailures;
        if ($this->shouldTripCircuitBreaker()) {
            $this->status = 'circuit_open';

            return true;
        }

        return false;
    }

    public function resetFailures(): void
    {
        $this->consecutiveFailures = 0;
    }
}
