<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Workflows\Infrastructure\Persistence\Pg;

use Closure;
use FlexChassis\Kernel\Database\StateMachineSqlGuard;
use FlexChassis\Kernel\StateMachine\StateMachine;
use FlexChassis\Kernel\StateMachine\TransitionGraph;
use FlexCrm\Modules\Workflows\Domain\Contracts\AutomationRunRepository;
use FlexCrm\Modules\Workflows\Domain\Entities\AutomationRun;
use FlexCrm\Modules\Workflows\Domain\Entities\AutomationStepLog;
use FlexCrm\Modules\Workflows\Domain\Enums\AutomationRunStatus;
use FlexCrm\Modules\Workflows\Domain\Enums\StepOutcomeState;
use Illuminate\Database\ConnectionInterface;
use Throwable;

/**
 * PostgreSQL 19 repository for `workflows.automation_runs` and `workflows.automation_step_logs`
 * using `INSERT ... ON CONFLICT (...) DO SELECT FOR SHARE RETURNING id, status` (zero XID burn).
 */
final readonly class PgAutomationRunRepository implements AutomationRunRepository
{
    /** @var Closure(Closure): mixed */
    private Closure $withConnection;

    /**
     * @param ConnectionInterface|(Closure(): ConnectionInterface) $connection
     * @param (Closure(Closure): mixed)|null $withinTenant Runs one repository operation in the verified tenant scope.
     */
    public function __construct(ConnectionInterface|Closure $connection, ?Closure $withinTenant = null, private ?StateMachineSqlGuard $stateGuard = null)
    {
        $run = $withinTenant ?? static fn (Closure $work): mixed => $work();
        $this->withConnection = static fn (Closure $work): mixed =>
            $run(static fn (): mixed => $work($connection instanceof Closure ? $connection() : $connection));
    }

    public function findById(string $companyId, string $runId, ?string $replicaCommitLsn = null): ?AutomationRun
    {
        return ($this->withConnection)(fn (ConnectionInterface $db): ?AutomationRun => $this->find($db, $companyId, $runId));
    }

    private function find(ConnectionInterface $db, string $companyId, string $runId): ?AutomationRun
    {
        $row = $db->selectOne(
            "SELECT *, encode(callback_secret_hash, 'hex') AS callback_secret_hex FROM workflows.automation_runs WHERE company_id = ?::uuid AND id = ?::uuid LIMIT 1",
            [$companyId, $runId],
            false,
        );

        return $row !== null ? $this->hydrateRun((array) $row) : null;
    }

    public function reserveRun(AutomationRun $candidate): array
    {
        return ($this->withConnection)(fn (ConnectionInterface $db): array => $this->reserve($db, $candidate));
    }

    private function reserve(ConnectionInterface $db, AutomationRun $candidate): array
    {
        // Barrier 2A: check/lock idempotency unique index (uq_auto_runs_idempotency)
        $existingIdem = $this->findConflictingByIdempotency($db, $candidate);
        if ($existingIdem !== null) {
            return [
                'run' => $existingIdem,
                'created' => false,
                'conflict_reason' => 'idempotency',
            ];
        }

        // Barrier 2B: check/lock stage transition unique index (uq_auto_runs_stage_transition)
        if ($candidate->stageTransitionId !== null) {
            $existingStage = $this->findConflictingByStageTransition($db, $candidate);
            if ($existingStage !== null) {
                return [
                    'run' => $existingStage,
                    'created' => false,
                    'conflict_reason' => 'stage_transition',
                ];
            }
        }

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

        // Barrier 2C: atomic PG 19 ON CONFLICT (correlation_antiloop) DO SELECT FOR SHARE
        $useSavepoint = method_exists($db, 'transactionLevel') && $db->transactionLevel() > 0;
        if ($useSavepoint) {
            $db->statement('SAVEPOINT wf_auto_reserve');
        }

        try {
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
                ON CONFLICT (account_id, correlation_id, rule_id, entity_ref)
                    DO SELECT FOR SHARE
                RETURNING id, status, idempotency_key
                SQL,
                $insertParams,
                false,
            );
            if ($useSavepoint) {
                $db->statement('RELEASE SAVEPOINT wf_auto_reserve');
            }
        } catch (Throwable $e) {
            if ($useSavepoint) {
                $db->statement('ROLLBACK TO SAVEPOINT wf_auto_reserve');
                $db->statement('RELEASE SAVEPOINT wf_auto_reserve');
            }
            if (! $this->isUniqueViolation($e)) {
                throw $e;
            }

            return $this->resolveConcurrentUniqueConflict($db, $candidate, $e);
        }

        $data = $row !== null ? (array) $row : [];
        if (($data['id'] ?? null) === $candidate->id) {
            return [
                'run' => $candidate,
                'created' => true,
                'conflict_reason' => null,
            ];
        }

        $existingId = (string) ($data['id'] ?? '');
        $existing = $existingId !== '' ? $this->find($db, $candidate->companyId, $existingId) : null;
        $returnedIdemKey = isset($data['idempotency_key']) && is_string($data['idempotency_key'])
            ? $data['idempotency_key']
            : ($existing?->idempotencyKey ?? '');

        $conflictReason = ($returnedIdemKey !== '' && $returnedIdemKey === $candidate->idempotencyKey)
            ? 'idempotency'
            : 'correlation_antiloop';

        if ($existing === null) {
            $existing = new AutomationRun(
                id: $existingId !== '' ? $existingId : $candidate->id,
                accountId: $candidate->accountId,
                companyId: $candidate->companyId,
                ruleId: $candidate->ruleId,
                entityRef: $candidate->entityRef,
                boardId: $candidate->boardId,
                stageIdAtStart: $candidate->stageIdAtStart,
                stageTransitionId: $candidate->stageTransitionId,
                correlationId: $candidate->correlationId,
                causationId: $candidate->causationId,
                causationDepth: $candidate->causationDepth,
                idempotencyKey: $returnedIdemKey !== '' ? $returnedIdemKey : $candidate->idempotencyKey,
                status: AutomationRunStatus::tryFrom((string) ($data['status'] ?? '')) ?? $candidate->status,
            );
        }

        return [
            'run' => $existing,
            'created' => false,
            'conflict_reason' => $conflictReason,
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
        ?string $callbackSecretHash = null,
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
        if ($callbackSecretHash !== null) {
            $hexHash = (strlen($callbackSecretHash) === 64 && ctype_xdigit($callbackSecretHash))
                ? strtolower($callbackSecretHash)
                : bin2hex($callbackSecretHash);
            $sets[] = "callback_secret_hash = decode(?, 'hex')";
            $bindings[] = $hexHash;
        }

        $bindings[] = $companyId;
        $bindings[] = $runId;

        ($this->withConnection)(function (ConnectionInterface $db) use ($sets, $bindings, $companyId, $runId, $status): void {
            $update = static fn (): bool => $db->statement(
                sprintf('UPDATE workflows.automation_runs SET %s WHERE company_id = ?::uuid AND id = ?::uuid', implode(', ', $sets)),
                $bindings,
            );
            if ($this->stateGuard === null) {
                $update();
                return;
            }
            $row = $db->selectOne('SELECT status FROM workflows.automation_runs WHERE company_id = ?::uuid AND id = ?::uuid FOR UPDATE',
                [$companyId, $runId], false) ?? throw new \LogicException('The automation run is unavailable.');
            $graph = TransitionGraph::fromArray([
                'queued' => ['running', 'waiting_wakeup', 'succeeded', 'halted_loop', 'throttled_quota'],
                'running' => ['waiting_hitl', 'waiting_callback', 'succeeded', 'partial_failure', 'failed'],
                'waiting_wakeup' => ['running', 'succeeded', 'cancelled_stage_exit', 'cancelled_condition_drift'],
                'waiting_hitl' => ['running', 'succeeded', 'failed'],
                'waiting_callback' => ['running', 'succeeded', 'failed'],
                'throttled_quota' => ['running'],
            ]);
            $machine = new StateMachine($graph, $this->stateGuard, ['workflows.automation_runs'], $db, gucName: 'flexcrm.fsm_guard_token');
            if (!$machine->fire($row, $status->value, $update)) {
                throw new \LogicException('The automation run status could not be updated.');
            }
        });
    }

    public function appendStepLog(AutomationStepLog $log): void
    {
        ($this->withConnection)(static fn (ConnectionInterface $db) => $db->statement(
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
        ));
    }

    public function listStepLogs(string $companyId, string $runId): array
    {
        $rows = ($this->withConnection)(static fn (ConnectionInterface $db) => $db->select(
            'SELECT * FROM workflows.automation_step_logs WHERE company_id = ?::uuid AND run_id = ?::uuid ORDER BY step_idx ASC, attempt ASC',
            [$companyId, $runId],
            false,
        ));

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
            callbackSecretHash: $this->decodeCallbackSecretHash($d),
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

    private function findConflictingByIdempotency(ConnectionInterface $db, AutomationRun $candidate): ?AutomationRun
    {
        $row = $db->selectOne(
            "SELECT *, encode(callback_secret_hash, 'hex') AS callback_secret_hex FROM workflows.automation_runs WHERE account_id = ?::uuid AND rule_id = ?::uuid AND entity_ref = ? AND idempotency_key = ? LIMIT 1 FOR SHARE",
            [$candidate->accountId, $candidate->ruleId, $candidate->entityRef, $candidate->idempotencyKey],
            false,
        );

        return $row !== null ? $this->hydrateRun((array) $row) : null;
    }

    private function findConflictingByStageTransition(ConnectionInterface $db, AutomationRun $candidate): ?AutomationRun
    {
        if ($candidate->stageTransitionId === null) {
            return null;
        }

        $row = $db->selectOne(
            "SELECT *, encode(callback_secret_hash, 'hex') AS callback_secret_hex FROM workflows.automation_runs WHERE account_id = ?::uuid AND rule_id = ?::uuid AND entity_ref = ? AND stage_transition_id = ?::uuid LIMIT 1 FOR SHARE",
            [$candidate->accountId, $candidate->ruleId, $candidate->entityRef, $candidate->stageTransitionId],
            false,
        );

        return $row !== null ? $this->hydrateRun((array) $row) : null;
    }

    /**
     * @return array{run: AutomationRun, created: bool, conflict_reason: ?string}
     */
    private function resolveConcurrentUniqueConflict(ConnectionInterface $db, AutomationRun $candidate, Throwable $e): array
    {
        $existingIdem = $this->findConflictingByIdempotency($db, $candidate);
        if ($existingIdem !== null) {
            return ['run' => $existingIdem, 'created' => false, 'conflict_reason' => 'idempotency'];
        }

        $existingStage = $this->findConflictingByStageTransition($db, $candidate);
        if ($existingStage !== null) {
            return ['run' => $existingStage, 'created' => false, 'conflict_reason' => 'stage_transition'];
        }

        $row = $db->selectOne(
            "SELECT *, encode(callback_secret_hash, 'hex') AS callback_secret_hex FROM workflows.automation_runs WHERE account_id = ?::uuid AND correlation_id = ?::uuid AND rule_id = ?::uuid AND entity_ref = ? LIMIT 1 FOR SHARE",
            [$candidate->accountId, $candidate->correlationId, $candidate->ruleId, $candidate->entityRef],
            false,
        );
        if ($row !== null) {
            return ['run' => $this->hydrateRun((array) $row), 'created' => false, 'conflict_reason' => 'correlation_antiloop'];
        }

        $msg = $e->getMessage();
        $reason = str_contains($msg, 'uq_auto_runs_stage_transition')
            ? 'stage_transition'
            : (str_contains($msg, 'uq_auto_runs_correlation_antiloop') ? 'correlation_antiloop' : 'idempotency');

        return ['run' => $candidate, 'created' => false, 'conflict_reason' => $reason];
    }

    private function isUniqueViolation(Throwable $e): bool
    {
        if ((string) $e->getCode() === '23505') {
            return true;
        }
        $msg = $e->getMessage();

        return str_contains($msg, '23505') || str_contains($msg, 'unique constraint');
    }

    /**
     * @param array<string, mixed> $d
     */
    private function decodeCallbackSecretHash(array $d): ?string
    {
        $hex = $d['callback_secret_hex'] ?? null;
        if (is_string($hex) && $hex !== '') {
            return strtolower($hex);
        }

        $raw = $d['callback_secret_hash'] ?? null;
        if (is_resource($raw)) {
            $contents = stream_get_contents($raw);
            $raw = is_string($contents) ? $contents : null;
        }
        if (! is_string($raw) || $raw === '') {
            return null;
        }
        if (str_starts_with($raw, '\\x')) {
            return strtolower(substr($raw, 2));
        }

        return strlen($raw) === 32 ? bin2hex($raw) : $raw;
    }
}
