<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Workflows\Infrastructure\Persistence\Pg;

use Closure;
use FlexCrm\Modules\Workflows\Domain\Contracts\AutomationRunRepository;
use FlexCrm\Modules\Workflows\Domain\Entities\AutomationRun;
use FlexCrm\Modules\Workflows\Domain\Entities\AutomationStepLog;
use FlexCrm\Modules\Workflows\Domain\Enums\AutomationRunStatus;
use FlexCrm\Modules\Workflows\Domain\Enums\StepOutcomeState;
use Illuminate\Database\ConnectionInterface;

/**
 * PostgreSQL 19 repository for `workflows.automation_runs` and `workflows.automation_step_logs`
 * using `INSERT ... ON CONFLICT (...) DO SELECT FOR SHARE RETURNING id, status` (zero XID burn).
 */
final readonly class PgAutomationRunRepository implements AutomationRunRepository
{
    /** @var Closure(): ConnectionInterface */
    private Closure $connection;

    /**
     * @param ConnectionInterface|(Closure(): ConnectionInterface) $connection
     */
    public function __construct(ConnectionInterface|Closure $connection)
    {
        $this->connection = $connection instanceof Closure
            ? $connection
            : static fn (): ConnectionInterface => $connection;
    }

    public function findById(string $companyId, string $runId, ?string $replicaCommitLsn = null): ?AutomationRun
    {
        $row = ($this->connection)()->selectOne(
            'SELECT * FROM workflows.automation_runs WHERE company_id = ?::uuid AND id = ?::uuid LIMIT 1',
            [$companyId, $runId],
            false,
        );

        return $row !== null ? $this->hydrateRun((array) $row) : null;
    }

    public function reserveRun(AutomationRun $candidate): array
    {
        $db = ($this->connection)();
        $insertParams = [
            $candidate->id,
            $candidate->accountId,
            $candidate->companyId,
            $candidate->ruleId,
            $candidate->entityRef,
            $candidate->boardId,
            $candidate->stageIdAtStart,
            $candidate->stageTransitionId,
            $candidate->correlationId,
            $candidate->causationId,
            $candidate->causationDepth,
            $candidate->idempotencyKey,
            $candidate->status->value,
            $candidate->currentStepIdx,
            json_encode($candidate->triggerSnapshot === [] ? (object) [] : $candidate->triggerSnapshot, JSON_THROW_ON_ERROR),
            json_encode($candidate->stepOutputs === [] ? (object) [] : $candidate->stepOutputs, JSON_THROW_ON_ERROR),
        ];

        // Barrier 2A: idempotency check via PG 19 ON CONFLICT DO SELECT FOR SHARE
        $row = $db->selectOne(
            <<<'SQL'
            INSERT INTO workflows.automation_runs (
                id, account_id, company_id, rule_id, entity_ref, board_id, stage_id_at_start,
                stage_transition_id, correlation_id, causation_id, causation_depth, idempotency_key,
                status, current_step_idx, trigger_snapshot, step_outputs
            ) VALUES (
                ?::uuid, ?::uuid, ?::uuid, ?::uuid, ?, ?::uuid, ?::uuid,
                ?::uuid, ?::uuid, ?::uuid, ?, ?,
                ?, ?, ?::jsonb, ?::jsonb
            )
            ON CONFLICT (account_id, rule_id, entity_ref, idempotency_key)
                DO SELECT FOR SHARE
            RETURNING id, status
            SQL,
            $insertParams,
            false,
        );

        $data = $row !== null ? (array) $row : [];
        if (($data['id'] ?? null) === $candidate->id) {
            return [
                'run' => $candidate,
                'created' => true,
                'conflict_reason' => null,
            ];
        }

        $existing = $this->findById($candidate->companyId, (string) ($data['id'] ?? $candidate->id)) ?? $candidate;

        return [
            'run' => $existing,
            'created' => false,
            'conflict_reason' => 'idempotency',
        ];
    }

    public function updateStatus(
        string $companyId,
        string $runId,
        AutomationRunStatus $status,
        ?int $currentStepIdx = null,
        ?string $wakeupId = null,
        ?string $hitlTokenId = null,
        ?array $stepOutputs = null,
        ?string $finishedAtIso = null,
    ): void {
        $sets = ['status = ?'];
        $bindings = [$status->value];

        if ($currentStepIdx !== null) {
            $sets[] = 'current_step_idx = ?';
            $bindings[] = $currentStepIdx;
        }
        if ($wakeupId !== null) {
            $sets[] = 'wakeup_id = ?::uuid';
            $bindings[] = $wakeupId;
        }
        if ($hitlTokenId !== null) {
            $sets[] = 'hitl_token_id = ?::uuid';
            $bindings[] = $hitlTokenId;
        }
        if ($stepOutputs !== null) {
            $sets[] = 'step_outputs = ?::jsonb';
            $bindings[] = json_encode($stepOutputs === [] ? (object) [] : $stepOutputs, JSON_THROW_ON_ERROR);
        }
        if ($finishedAtIso !== null) {
            $sets[] = 'finished_at = ?::timestamptz';
            $bindings[] = $finishedAtIso;
        }

        $bindings[] = $companyId;
        $bindings[] = $runId;

        ($this->connection)()->statement(
            sprintf('UPDATE workflows.automation_runs SET %s WHERE company_id = ?::uuid AND id = ?::uuid', implode(', ', $sets)),
            $bindings,
        );
    }

    public function appendStepLog(AutomationStepLog $log): void
    {
        ($this->connection)()->statement(
            <<<'SQL'
            INSERT INTO workflows.automation_step_logs (
                id, account_id, company_id, run_id, step_idx, robot_code, provider_app_id,
                status, attempt, duration_ms, eval_trace, input_snapshot, output_snapshot,
                error_code, error_detail
            ) VALUES (
                ?::uuid, ?::uuid, ?::uuid, ?::uuid, ?, ?, ?::uuid,
                ?, ?, ?, ?::jsonb, ?::jsonb, ?::jsonb,
                ?, ?
            )
            SQL,
            [
                $log->id,
                $log->accountId,
                $log->companyId,
                $log->runId,
                $log->stepIdx,
                $log->robotCode,
                $log->providerAppId,
                $log->status->value,
                $log->attempt,
                $log->durationMs,
                json_encode($log->evalTrace === [] ? (object) [] : $log->evalTrace, JSON_THROW_ON_ERROR),
                json_encode($log->inputSnapshot === [] ? (object) [] : $log->inputSnapshot, JSON_THROW_ON_ERROR),
                json_encode($log->outputSnapshot === [] ? (object) [] : $log->outputSnapshot, JSON_THROW_ON_ERROR),
                $log->errorCode,
                $log->errorDetail,
            ],
        );
    }

    public function listStepLogs(string $companyId, string $runId): array
    {
        $rows = ($this->connection)()->select(
            'SELECT * FROM workflows.automation_step_logs WHERE company_id = ?::uuid AND run_id = ?::uuid ORDER BY step_idx ASC, attempt ASC',
            [$companyId, $runId],
            false,
        );

        return array_map(fn (mixed $r): AutomationStepLog => $this->hydrateLog((array) $r), $rows);
    }

    /**
     * @param array<string, mixed> $d
     */
    private function hydrateRun(array $d): AutomationRun
    {
        $trigger = is_string($d['trigger_snapshot'] ?? null)
            ? (json_decode($d['trigger_snapshot'], true) ?: [])
            : (is_array($d['trigger_snapshot'] ?? null) ? $d['trigger_snapshot'] : []);
        $outputs = is_string($d['step_outputs'] ?? null)
            ? (json_decode($d['step_outputs'], true) ?: [])
            : (is_array($d['step_outputs'] ?? null) ? $d['step_outputs'] : []);

        return new AutomationRun(
            id: (string) ($d['id'] ?? ''),
            accountId: (string) ($d['account_id'] ?? ''),
            companyId: (string) ($d['company_id'] ?? ''),
            ruleId: (string) ($d['rule_id'] ?? ''),
            entityRef: (string) ($d['entity_ref'] ?? ''),
            boardId: isset($d['board_id']) && is_string($d['board_id']) ? $d['board_id'] : null,
            stageIdAtStart: isset($d['stage_id_at_start']) && is_string($d['stage_id_at_start']) ? $d['stage_id_at_start'] : null,
            stageTransitionId: isset($d['stage_transition_id']) && is_string($d['stage_transition_id']) ? $d['stage_transition_id'] : null,
            correlationId: (string) ($d['correlation_id'] ?? ''),
            causationId: (string) ($d['causation_id'] ?? ''),
            causationDepth: (int) ($d['causation_depth'] ?? 0),
            idempotencyKey: (string) ($d['idempotency_key'] ?? ''),
            status: AutomationRunStatus::from((string) ($d['status'] ?? 'queued')),
            currentStepIdx: (int) ($d['current_step_idx'] ?? 0),
            wakeupId: isset($d['wakeup_id']) && is_string($d['wakeup_id']) ? $d['wakeup_id'] : null,
            hitlTokenId: isset($d['hitl_token_id']) && is_string($d['hitl_token_id']) ? $d['hitl_token_id'] : null,
            callbackSecretHash: isset($d['callback_secret_hash']) && is_string($d['callback_secret_hash']) ? $d['callback_secret_hash'] : null,
            aiCreditsReserved: (int) ($d['ai_credits_reserved'] ?? 0),
            aiCreditsConsumed: (int) ($d['ai_credits_consumed'] ?? 0),
            triggerSnapshot: $trigger,
            stepOutputs: $outputs,
            startedAtIso: isset($d['started_at']) && is_string($d['started_at']) ? $d['started_at'] : null,
            finishedAtIso: isset($d['finished_at']) && is_string($d['finished_at']) ? $d['finished_at'] : null,
        );
    }

    /**
     * @param array<string, mixed> $d
     */
    private function hydrateLog(array $d): AutomationStepLog
    {
        return new AutomationStepLog(
            id: (string) ($d['id'] ?? ''),
            accountId: (string) ($d['account_id'] ?? ''),
            companyId: (string) ($d['company_id'] ?? ''),
            runId: (string) ($d['run_id'] ?? ''),
            stepIdx: (int) ($d['step_idx'] ?? 0),
            robotCode: (string) ($d['robot_code'] ?? ''),
            providerAppId: isset($d['provider_app_id']) && is_string($d['provider_app_id']) ? $d['provider_app_id'] : null,
            status: StepOutcomeState::from((string) ($d['status'] ?? 'succeeded')),
            attempt: (int) ($d['attempt'] ?? 1),
            durationMs: (int) ($d['duration_ms'] ?? 0),
            evalTrace: is_string($d['eval_trace'] ?? null) ? (json_decode($d['eval_trace'], true) ?: []) : [],
            inputSnapshot: is_string($d['input_snapshot'] ?? null) ? (json_decode($d['input_snapshot'], true) ?: []) : [],
            outputSnapshot: is_string($d['output_snapshot'] ?? null) ? (json_decode($d['output_snapshot'], true) ?: []) : [],
            errorCode: isset($d['error_code']) && is_string($d['error_code']) ? $d['error_code'] : null,
            errorDetail: isset($d['error_detail']) && is_string($d['error_detail']) ? $d['error_detail'] : null,
            createdAtIso: isset($d['created_at']) && is_string($d['created_at']) ? $d['created_at'] : null,
        );
    }
}
