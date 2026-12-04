<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Workflows\Domain\Entities;

use FlexCrm\Modules\Workflows\Domain\Enums\AutomationRunStatus;
use FlexCrm\Modules\Workflows\Domain\ValueObjects\CausationEnvelope;

/**
 * Execution run of a stage automation rule (`workflows.automation_runs`).
 */
final class AutomationRun
{
    public readonly string $entityRef;

    /**
     * @param array<string, mixed> $triggerSnapshot
     * @param array<string, mixed> $stepOutputs
     */
    public function __construct(
        public readonly string $id,
        public readonly string $accountId,
        public readonly string $companyId,
        public readonly string $ruleId,
        string $entityRef,
        public readonly ?string $boardId,
        public readonly ?string $stageIdAtStart,
        public readonly ?string $stageTransitionId,
        public readonly string $correlationId,
        public readonly string $causationId,
        public readonly int $causationDepth,
        public readonly string $idempotencyKey,
        public AutomationRunStatus $status = AutomationRunStatus::Queued,
        public int $currentStepIdx = 0,
        public ?string $wakeupId = null,
        public ?string $hitlTokenId = null,
        public ?string $callbackSecretHash = null,
        public int $aiCreditsReserved = 0,
        public int $aiCreditsConsumed = 0,
        public array $triggerSnapshot = [],
        public array $stepOutputs = [],
        public ?string $startedAtIso = null,
        public ?string $finishedAtIso = null,
    ) {
        $this->entityRef = CausationEnvelope::assertEntityRef($entityRef);
    }
}
