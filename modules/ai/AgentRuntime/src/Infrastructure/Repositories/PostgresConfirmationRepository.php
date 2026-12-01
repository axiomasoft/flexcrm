<?php

declare(strict_types=1);

namespace FlexCrm\Modules\AgentRuntime\Infrastructure\Repositories;

use FlexCrm\Modules\AgentRuntime\Application\Ports\ConfirmationStore;
use FlexCrm\Modules\AgentRuntime\Contracts\{RuntimeFailure, RuntimePrincipal, ToolCommand, ToolTarget};
use FlexCrm\Modules\AgentRuntime\Domain\{ApprovalProof, ConfirmationDispatch, Integrity, ToolPreview};
use Illuminate\Database\PostgresConnection;
use stdClass;

final readonly class PostgresConfirmationRepository implements ConfirmationStore
{
    public function __construct(private TenantAgentDatabase $db) {}

    public function prepare(RuntimePrincipal $scope, ToolPreview $preview): ToolPreview
    {
        return $this->db->run($scope, function (PostgresConnection $db) use ($scope, $preview): ToolPreview {
            $this->lock($db, $scope, $preview->key);
            $inserted = $db->affectingStatement(<<<'SQL'
                INSERT INTO ai.ai_hitl_approval_overlays (
                    company_id, preview_id, run_id, session_id, tool_canonical_name, contract_hash,
                    required_domain_capability, at1_idempotency_key, args_fingerprint, target_entity_type, target_entity_id,
                    expected_entity_version, initiator_actor_id, initiator_active_role_id, initiator_policy_epoch,
                    tariff_epoch, encrypted_preview, status, expires_at)
                SELECT ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 'prepared_awaiting_hitl', now() + interval '300 seconds'
                WHERE NOT EXISTS (SELECT 1 FROM ai.ai_taint_sessions WHERE company_id = ? AND session_id = ? AND fenced_at IS NOT NULL)
                ON CONFLICT (company_id, at1_idempotency_key) DO NOTHING
                SQL, [$scope->company(), $preview->id, $preview->runId, $preview->sessionId, $preview->tool,
                    $preview->contractHash, $preview->capability, $preview->key, $preview->fingerprint, $preview->target->type,
                    $preview->target->id, $preview->expectedVersion, $preview->actor, $preview->role, $preview->policyEpoch,
                    $preview->tariffEpoch, $preview->sealed, $scope->company(), $preview->sessionId]);
            $row = $db->selectOne('SELECT *, expires_at <= clock_timestamp() AS expired FROM ai.ai_hitl_approval_overlays
                WHERE company_id = ? AND at1_idempotency_key = ?', [$scope->company(), $preview->key], false);
            if ($row === null) {
                throw new RuntimeFailure(409, 'context_role_switched');
            }
            if ($row->run_id !== $preview->runId || !hash_equals($row->args_fingerprint, $preview->fingerprint)) {
                throw new RuntimeFailure(403, 'confirmation_args_mismatch');
            }
            if ($row->expired === true || $row->status === 'invalidated_policy_drift') {
                throw new RuntimeFailure(403, 'invalidated_policy_drift');
            }
            if ($inserted === 1) {
                $db->insert(<<<'SQL'
                    INSERT INTO ai.ai_stream_events (company_id, session_id, run_id, event_type, payload)
                    VALUES (?, ?, ?, 'ai.confirmation.prepared', CAST(? AS jsonb))
                    SQL, [$scope->company(), $preview->sessionId, $preview->runId, json_encode([
                        'preview_id' => $preview->id, 'actor_type' => ToolCommand::ACTOR_TYPE,
                    ], JSON_THROW_ON_ERROR)]);
            }

            return $this->preview($row);
        });
    }

    public function find(RuntimePrincipal $scope, string $id): ToolPreview
    {
        return $this->db->run($scope, fn (PostgresConnection $db): ToolPreview => $this->preview($this->row($db, $scope, $id)));
    }

    public function claim(ToolPreview $preview, ApprovalProof $proof, Integrity $observed): ConfirmationDispatch
    {
        $scope = $proof->approver;

        return $this->db->run($scope, function (PostgresConnection $db) use ($scope, $preview, $proof, $observed): ConfirmationDispatch {
            $this->lock($db, $scope, $preview->key);
            $this->lock($db, $scope, 'session:'.$preview->sessionId);
            $row = $this->row($db, $scope, $preview->id, forUpdate: true);
            if (!hash_equals($row->args_fingerprint, $proof->fingerprint) || $row->at1_idempotency_key !== $proof->key
                || $row->run_id !== $preview->runId || $row->encrypted_preview !== $preview->sealed) {
                throw new RuntimeFailure(403, 'confirmation_args_mismatch');
            }
            if ($row->status === 'invalidated_policy_drift'
                || ($row->status === 'prepared_awaiting_hitl' && ($row->expired === true || $row->fenced === true))) {
                throw new RuntimeFailure(403, 'invalidated_policy_drift');
            }
            if ((int) $row->integrity > $observed->value) {
                throw new RuntimeFailure(409, 'context_changed');
            }
            if ($row->status !== 'prepared_awaiting_hitl') {
                if ($row->approver_actor_id !== $scope->actor() || $row->approver_active_role_id !== $scope->role()
                    || $row->approver_policy_epoch !== $scope->policyEpoch || $row->confirmation_channel !== $proof->channel->value) {
                    throw new RuntimeFailure(403, 'approval_forbidden');
                }
                if ($row->status === 'dispatching') {
                    return new ConfirmationDispatch(resume: true);
                }
                $cached = $db->selectOne('SELECT http_status, response_json FROM ai.ai_tool_dedupe
                    WHERE company_id = ? AND at1_idempotency_key = ? AND args_fingerprint = ? AND expires_at > clock_timestamp()',
                    [$scope->company(), $preview->key, $preview->fingerprint], false);
                if ($cached === null) {
                    throw new RuntimeFailure(403, 'invalidated_policy_drift');
                }

                return new ConfirmationDispatch(response: json_decode($cached->response_json, true, flags: JSON_THROW_ON_ERROR),
                    status: (int) $cached->http_status);
            }

            $db->update(<<<'SQL'
                UPDATE ai.ai_hitl_approval_overlays SET status = 'dispatching', approver_actor_id = ?,
                    approver_active_role_id = ?, approver_policy_epoch = ?, confirmation_channel = ?, proof_digest = ?
                WHERE company_id = ? AND preview_id = ?
                SQL, [$scope->actor(), $scope->role(), $scope->policyEpoch, $proof->channel->value, $proof->digest,
                    $scope->company(), $preview->id]);

            return new ConfirmationDispatch();
        });
    }

    public function finish(ToolPreview $preview, ApprovalProof $proof, int $status, array $response): void
    {
        $scope = $proof->approver;
        $this->db->run($scope, function (PostgresConnection $db) use ($scope, $preview, $status, $response): void {
            $this->lock($db, $scope, $preview->key);
            $updated = $db->update(<<<'SQL'
                UPDATE ai.ai_hitl_approval_overlays SET status = ?
                WHERE company_id = ? AND preview_id = ? AND args_fingerprint = ? AND status = 'dispatching'
                SQL, [$status === 200 ? 'committed' : 'failed_terminal', $scope->company(), $preview->id, $preview->fingerprint]);
            if ($updated === 1) {
                $db->insert(<<<'SQL'
                    INSERT INTO ai.ai_tool_dedupe (company_id, at1_idempotency_key, args_fingerprint, http_status, response_json, expires_at)
                    VALUES (?, ?, ?, ?, CAST(? AS jsonb), now() + interval '24 hours')
                    SQL, [$scope->company(), $preview->key, $preview->fingerprint, $status, json_encode($response, JSON_THROW_ON_ERROR)]);
            }
        });
    }

    private function lock(PostgresConnection $db, RuntimePrincipal $scope, string $key): void
    {
        if ($db->scalar('SELECT pg_try_advisory_xact_lock(hashtextextended(?, 0))', [$scope->company().':'.$key], false) !== true) {
            throw new RuntimeFailure(409, 'command_in_progress');
        }
    }

    private function row(PostgresConnection $db, RuntimePrincipal $scope, string $id, bool $forUpdate = false): stdClass
    {
        $lock = $forUpdate ? ' FOR UPDATE OF a' : '';
        $row = $db->selectOne(<<<SQL
            SELECT a.*, a.expires_at <= clock_timestamp() AS expired, t.fenced_at IS NOT NULL AS fenced,
                greatest(r.taint_integrity_level, t.max_taint_level) AS integrity
            FROM ai.ai_hitl_approval_overlays a
            JOIN ai.ai_agent_runs_overlay r ON (r.company_id, r.run_id) = (a.company_id, a.run_id)
            LEFT JOIN ai.ai_taint_sessions t ON (a.company_id, a.session_id) = (t.company_id, t.session_id)
            WHERE a.company_id = ? AND a.preview_id = ?{$lock}
            SQL, [$scope->company(), $id], false);

        return $row ?? throw new RuntimeFailure(403, 'confirmation_unavailable');
    }

    private function preview(stdClass $row): ToolPreview
    {
        return new ToolPreview($row->preview_id, $row->run_id, $row->session_id, $row->tool_canonical_name, $row->contract_hash,
            $row->required_domain_capability, $row->at1_idempotency_key, $row->args_fingerprint,
            new ToolTarget($row->target_entity_type, $row->target_entity_id), (int) $row->expected_entity_version,
            $row->initiator_actor_id, $row->initiator_active_role_id, (int) $row->initiator_policy_epoch,
            (int) $row->tariff_epoch, $row->encrypted_preview, $row->status, $row->expired === true);
    }
}
