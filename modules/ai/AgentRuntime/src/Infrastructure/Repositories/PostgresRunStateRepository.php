<?php

declare(strict_types=1);

namespace FlexCrm\Modules\AgentRuntime\Infrastructure\Repositories;

use FlexChassis\Kernel\Scope\ScopeContext;
use FlexCrm\Modules\AgentRuntime\Application\Ports\RunStateStore;
use FlexCrm\Modules\AgentRuntime\Contracts\{RunContext, RuntimeFailure, RuntimePrincipal};
use FlexCrm\Modules\AgentRuntime\Domain\{Integrity, RunState};
use Illuminate\Database\PostgresConnection;

final readonly class PostgresRunStateRepository implements RunStateStore
{
    public function __construct(private TenantAgentDatabase $db) {}

    public function active(RunContext $run): RunState
    {
        $live = $this->load($run->initiator, $run->runId);
        $actual = $live->context;
        if ($actual->initiator->actor() !== $run->initiator->actor() || $actual->sessionId !== $run->sessionId
            || $actual->agentRoleId !== $run->agentRoleId) {
            throw new RuntimeFailure(403, 'run_unavailable');
        }
        if ($actual->initiator->role() !== $run->initiator->role()
            || $actual->initiator->policyEpoch !== $run->initiator->policyEpoch
            || $actual->initiator->tariffEpoch !== $run->initiator->tariffEpoch) {
            throw new RuntimeFailure(409, 'context_role_switched');
        }

        return $live;
    }

    public function load(RuntimePrincipal $viewer, string $runId): RunState
    {
        return $this->db->run($viewer, function (PostgresConnection $db) use ($viewer, $runId): RunState {
            $row = $db->selectOne(<<<'SQL'
                SELECT r.*, d.agent_role_id, d.egress_pii_mode, t.fenced_at,
                    greatest(r.taint_integrity_level, t.max_taint_level) AS integrity
                FROM ai.ai_agent_runs_overlay r
                JOIN ai.ai_agent_definitions_overlay d ON (d.company_id, d.id) = (r.company_id, r.agent_definition_id)
                LEFT JOIN ai.ai_taint_sessions t ON (t.company_id, t.session_id) = (r.company_id, r.session_id)
                WHERE r.company_id = ? AND r.run_id = ? AND d.status = 'published'
                SQL, [$viewer->company(), $runId], false);
            if ($row === null) {
                throw new RuntimeFailure(403, 'run_unavailable');
            }
            if ($row->fenced_at !== null) {
                throw new RuntimeFailure(409, 'context_role_switched');
            }
            $scope = $viewer->scope;
            $initiator = new RuntimePrincipal(new ScopeContext(
                'flexcrm', $scope->accountId, $scope->incarnation, $viewer->company(), $scope->scopeMode,
                [$viewer->company()], $row->initiator_actor_id, $row->active_role_id, $scope->searchPath,
                activeRoleSlug: $row->active_role_slug, scopeGucNoun: 'company', binding: $scope->binding,
            ), (int) $row->policy_epoch, (int) $row->tariff_epoch);

            return new RunState(new RunContext($initiator, $runId, $row->session_id, $row->agent_role_id,
                $row->egress_pii_mode === 'rf_local_only'), Integrity::from((int) $row->integrity),
                json_decode($row->trusted_intent_classes, true, flags: JSON_THROW_ON_ERROR));
        });
    }

    public function latch(RunContext $run, Integrity $integrity): void
    {
        $this->db->run($run->initiator, function (PostgresConnection $db) use ($run, $integrity): void {
            $scope = $run->initiator;
            if ($db->scalar('SELECT pg_try_advisory_xact_lock(hashtextextended(?, 0))',
                [$scope->company().':session:'.$run->sessionId], false) !== true) {
                throw new RuntimeFailure(409, 'command_in_progress');
            }
            $changed = $db->affectingStatement(<<<'SQL'
                UPDATE ai.ai_agent_runs_overlay SET taint_integrity_level = greatest(taint_integrity_level, ?)
                WHERE company_id = ? AND run_id = ? AND session_id = ? AND initiator_actor_id = ? AND active_role_id = ?
                SQL, [$integrity->value, $scope->company(), $run->runId, $run->sessionId, $scope->actor(), $scope->role()]);
            if ($changed !== 1) {
                throw new RuntimeFailure(403, 'run_unavailable');
            }
            $db->statement(<<<'SQL'
                INSERT INTO ai.ai_taint_sessions (company_id, session_id, max_taint_level) VALUES (?, ?, ?)
                ON CONFLICT (session_id) DO UPDATE SET max_taint_level = greatest(
                    ai_taint_sessions.max_taint_level, EXCLUDED.max_taint_level), updated_at = now()
                SQL, [$scope->company(), $run->sessionId, $integrity->value]);
        });
    }

    public function fence(RuntimePrincipal $scope, string $changeId, int $watermark, ?string $previousRole): void
    {
        $this->db->run($scope, function (PostgresConnection $db) use ($scope, $changeId, $watermark, $previousRole): void {
            $filter = $previousRole === null
                ? '(r.policy_epoch < ? OR r.tariff_epoch < ?)'
                : 'r.initiator_actor_id = ? AND r.active_role_id = ?';
            $criteria = $previousRole === null ? [$scope->policyEpoch, $scope->tariffEpoch] : [$scope->actor(), $previousRole];
            $db->affectingStatement(<<<SQL
                UPDATE ai.ai_hitl_approval_overlays a SET status = 'invalidated_policy_drift'
                FROM ai.ai_agent_runs_overlay r WHERE (r.company_id, r.run_id) = (a.company_id, a.run_id)
                    AND a.company_id = ? AND a.status = 'prepared_awaiting_hitl' AND {$filter}
                SQL, [$scope->company(), ...$criteria]);
            $db->statement(<<<SQL
                INSERT INTO ai.ai_taint_sessions (company_id, session_id, max_taint_level, fenced_at)
                SELECT r.company_id, r.session_id, max(r.taint_integrity_level), clock_timestamp()
                FROM ai.ai_agent_runs_overlay r WHERE r.company_id = ? AND {$filter}
                GROUP BY r.company_id, r.session_id ORDER BY r.session_id
                ON CONFLICT (session_id) DO UPDATE SET fenced_at = coalesce(ai_taint_sessions.fenced_at, EXCLUDED.fenced_at),
                    max_taint_level = greatest(ai_taint_sessions.max_taint_level, EXCLUDED.max_taint_level), updated_at = now()
                SQL, [$scope->company(), ...$criteria]);
            $source = 'access-context:'.$changeId;
            $db->statement('INSERT INTO ai_agt.source_fences (tenant_id, id, watermark, closed) VALUES (?, ?, ?, true)
                ON CONFLICT (tenant_id, id) DO NOTHING', [$scope->company(), $source, $watermark]);
            $db->statement('INSERT INTO ai_agt.source_invalidation_receipts (tenant_id, id, payload_hash, source_ref, watermark)
                VALUES (?, ?, ?, ?, ?) ON CONFLICT (tenant_id, id) DO NOTHING',
                [$scope->company(), $source, hash('sha256', $source.':'.$watermark), $source, $watermark]);
        });
    }
}
