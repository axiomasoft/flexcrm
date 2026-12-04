<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Workflows\Infrastructure\Persistence\Pg;

use Closure;
use FlexCrm\Modules\Workflows\Domain\Contracts\WorkflowExecutionRepository;
use FlexCrm\Modules\Workflows\Domain\Entities\StepToken;
use FlexCrm\Modules\Workflows\Domain\Entities\WorkflowExecution;
use Illuminate\Database\ConnectionInterface;

/**
 * PostgreSQL 19 repository for `workflows.executions` and `workflows.step_tokens`
 * using `FOR UPDATE SKIP LOCKED` for contention-free token claiming.
 */
final readonly class PgWorkflowExecutionRepository implements WorkflowExecutionRepository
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

    public function findById(string $companyId, string $executionId): ?WorkflowExecution
    {
        $row = ($this->connection)()->selectOne(
            'SELECT * FROM workflows.executions WHERE company_id = ?::uuid AND id = ?::uuid LIMIT 1',
            [$companyId, $executionId],
            false,
        );

        return $row !== null ? $this->hydrateExecution((array) $row) : null;
    }

    public function save(WorkflowExecution $execution): WorkflowExecution
    {
        ($this->connection)()->statement(
            <<<'SQL'
            INSERT INTO workflows.executions (
                id, company_id, definition_id, definition_version, entity_type, entity_id,
                requester_user_id, runtime_backend, external_run_id, state, causation_depth,
                correlation_id, context_json, started_at, finished_at
            ) VALUES (
                ?::uuid, ?::uuid, ?::uuid, ?, ?, ?::uuid,
                ?::uuid, ?, ?, ?, ?,
                ?::uuid, ?::jsonb, COALESCE(?::timestamptz, pg_catalog.clock_timestamp()), ?::timestamptz
            )
            ON CONFLICT (id) DO UPDATE SET
                state = EXCLUDED.state,
                external_run_id = EXCLUDED.external_run_id,
                context_json = EXCLUDED.context_json,
                finished_at = EXCLUDED.finished_at
            SQL,
            [
                $execution->id,
                $execution->companyId,
                $execution->definitionId,
                $execution->definitionVersion,
                $execution->entityType,
                $execution->entityId,
                $execution->requesterUserId,
                $execution->runtimeBackend,
                $execution->externalRunId,
                $execution->state,
                $execution->causationDepth,
                $execution->correlationId,
                json_encode($execution->context === [] ? (object) [] : $execution->context, JSON_THROW_ON_ERROR),
                $execution->startedAtIso,
                $execution->finishedAtIso,
            ],
        );

        return $execution;
    }

    public function updateState(WorkflowExecution $execution, string $targetState, ?string $finishedAtIso = null): WorkflowExecution
    {
        $execution->state = $targetState;
        $execution->finishedAtIso = $finishedAtIso;

        ($this->connection)()->statement(
            <<<'SQL'
            UPDATE workflows.executions
            SET state = ?, context_json = ?::jsonb, finished_at = ?::timestamptz
            WHERE company_id = ?::uuid AND id = ?::uuid
            SQL,
            [
                $targetState,
                json_encode($execution->context === [] ? (object) [] : $execution->context, JSON_THROW_ON_ERROR),
                $finishedAtIso,
                $execution->companyId,
                $execution->id,
            ],
        );

        return $execution;
    }

    public function claimNextActiveToken(string $companyId, string $executionId): ?StepToken
    {
        $row = ($this->connection)()->selectOne(
            <<<'SQL'
            SELECT *
            FROM workflows.step_tokens
            WHERE company_id = ?::uuid AND execution_id = ?::uuid AND status = 'active'
            ORDER BY created_at ASC, id ASC
            FOR UPDATE SKIP LOCKED
            LIMIT 1
            SQL,
            [$companyId, $executionId],
            false,
        );

        return $row !== null ? $this->hydrateToken((array) $row) : null;
    }

    public function saveToken(StepToken $token): StepToken
    {
        ($this->connection)()->statement(
            <<<'SQL'
            INSERT INTO workflows.step_tokens (
                id, company_id, execution_id, parent_token_id, node_id, node_type,
                status, arrived_branches, expected_branches, fencing_token, lease_expires_at
            ) VALUES (
                ?::uuid, ?::uuid, ?::uuid, ?::uuid, ?, ?,
                ?, ?, ?, ?, ?::timestamptz
            )
            ON CONFLICT (id) DO UPDATE SET
                status = EXCLUDED.status,
                arrived_branches = EXCLUDED.arrived_branches,
                fencing_token = workflows.step_tokens.fencing_token + 1,
                updated_at = pg_catalog.clock_timestamp()
            SQL,
            [
                $token->id,
                $token->companyId,
                $token->executionId,
                $token->parentTokenId,
                $token->nodeId,
                $token->nodeType,
                $token->status,
                $token->arrivedBranches,
                $token->expectedBranches,
                $token->fencingToken,
                $token->leaseExpiresAtIso,
            ],
        );

        return $token;
    }

    public function listTokens(string $companyId, string $executionId): array
    {
        $rows = ($this->connection)()->select(
            'SELECT * FROM workflows.step_tokens WHERE company_id = ?::uuid AND execution_id = ?::uuid ORDER BY created_at ASC, id ASC',
            [$companyId, $executionId],
            false,
        );

        return array_map(fn (mixed $r): StepToken => $this->hydrateToken((array) $r), $rows);
    }

    /**
     * @param array<string, mixed> $d
     */
    private function hydrateExecution(array $d): WorkflowExecution
    {
        $ctx = is_string($d['context_json'] ?? null)
            ? (json_decode($d['context_json'], true) ?: [])
            : (is_array($d['context_json'] ?? null) ? $d['context_json'] : []);

        return new WorkflowExecution(
            id: (string) ($d['id'] ?? ''),
            companyId: (string) ($d['company_id'] ?? ''),
            definitionId: (string) ($d['definition_id'] ?? ''),
            definitionVersion: (int) ($d['definition_version'] ?? 1),
            entityType: (string) ($d['entity_type'] ?? ''),
            entityId: (string) ($d['entity_id'] ?? ''),
            requesterUserId: (string) ($d['requester_user_id'] ?? ''),
            runtimeBackend: (string) ($d['runtime_backend'] ?? 'pg_dag'),
            externalRunId: isset($d['external_run_id']) && is_string($d['external_run_id']) ? $d['external_run_id'] : null,
            state: (string) ($d['state'] ?? 'running'),
            causationDepth: (int) ($d['causation_depth'] ?? 0),
            correlationId: isset($d['correlation_id']) && is_string($d['correlation_id']) ? $d['correlation_id'] : null,
            context: $ctx,
            startedAtIso: isset($d['started_at']) && is_string($d['started_at']) ? $d['started_at'] : null,
            finishedAtIso: isset($d['finished_at']) && is_string($d['finished_at']) ? $d['finished_at'] : null,
        );
    }

    /**
     * @param array<string, mixed> $d
     */
    private function hydrateToken(array $d): StepToken
    {
        return new StepToken(
            id: (string) ($d['id'] ?? ''),
            companyId: (string) ($d['company_id'] ?? ''),
            executionId: (string) ($d['execution_id'] ?? ''),
            parentTokenId: isset($d['parent_token_id']) && is_string($d['parent_token_id']) ? $d['parent_token_id'] : null,
            nodeId: (string) ($d['node_id'] ?? ''),
            nodeType: (string) ($d['node_type'] ?? ''),
            status: (string) ($d['status'] ?? 'active'),
            arrivedBranches: (int) ($d['arrived_branches'] ?? 0),
            expectedBranches: (int) ($d['expected_branches'] ?? 0),
            fencingToken: (int) ($d['fencing_token'] ?? 1),
            leaseExpiresAtIso: isset($d['lease_expires_at']) && is_string($d['lease_expires_at']) ? $d['lease_expires_at'] : null,
        );
    }
}
