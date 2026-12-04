<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Workflows\Domain\Contracts;

use FlexCrm\Modules\Workflows\Domain\Entities\AutomationRun;
use FlexCrm\Modules\Workflows\Domain\Entities\AutomationStepLog;
use FlexCrm\Modules\Workflows\Domain\Enums\AutomationRunStatus;

/**
 * Repository for `workflows.automation_runs` and `workflows.automation_step_logs`
 * enforcing PG 19 `INSERT ... ON CONFLICT DO SELECT FOR SHARE` anti-loop & idempotency barriers.
 */
interface AutomationRunRepository
{
    public function findById(string $companyId, string $runId, ?string $replicaCommitLsn = null): ?AutomationRun;

    /**
     * Atomically reserves a run row using PG 19 `ON CONFLICT DO SELECT FOR SHARE`.
     *
     * @return array{run: AutomationRun, created: bool, conflict_reason: ?string}
     */
    #[\NoDiscard]
    public function reserveRun(AutomationRun $candidate): array;

    public function updateStatus(
        string $companyId,
        string $runId,
        AutomationRunStatus $status,
        ?int $currentStepIdx = null,
        ?string $wakeupId = null,
        ?string $hitlTokenId = null,
        ?array $stepOutputs = null,
        ?string $finishedAtIso = null,
        ?string $callbackSecretHash = null,
    ): void;

    public function appendStepLog(AutomationStepLog $log): void;

    /**
     * @return list<AutomationStepLog>
     */
    public function listStepLogs(string $companyId, string $runId): array;
}
