<?php

declare(strict_types=1);

namespace FlexCrm\Modules\ExternalEgress\Infrastructure\Proxyma;

use DateTimeImmutable;
use FlexChassis\Kernel\Database\TenantSqlTransaction;
use FlexChassis\Kernel\Database\TransactionState;
use FlexChassis\Kernel\Scope\SchemaSearchPath;
use FlexChassis\Kernel\Scope\ScopeContext;
use FlexChassis\Kernel\Scope\ScopeMode;
use FlexChassis\Kernel\Scope\TenantBindingExpectation;
use FlexChassis\Runtime\PostgresIdentity;
use FlexChassis\Wire\Server\WireCall;
use FlexChassis\Wire\WireError;
use Illuminate\Database\Connection;
use Illuminate\Database\DatabaseManager;
use LogicException;
use Proxyma\Contracts\Admission\OwnerAuthority;
use Proxyma\Contracts\Admission\SqlConnectionParticipant;
use Proxyma\Domain\Execution\{BlockedReason, ExecutionBlocked, LockedOwnerState, LockedTransactionContext, OwnerRef, OwnerSnapshot};
use stdClass;

final readonly class ConstructionOwnerAuthority implements OwnerAuthority, SqlConnectionParticipant
{
    public function __construct(private DatabaseManager $connections) {}

    public function connection(): Connection
    {
        return $this->connections->connection('pgsql');
    }

    public function connectionName(): string
    {
        return $this->connection()->getName();
    }

    public function snapshot(OwnerRef $owner): ?OwnerSnapshot
    {
        $row = $this->owner($owner);
        return $row === null ? null : new OwnerSnapshot($owner, new DateTimeImmutable($row->deadline));
    }

    public function validateSnapshot(OwnerRef $owner, OwnerSnapshot $snapshot): bool
    {
        return $owner->matchesIdentityAndToken($snapshot->owner) && $snapshot->deadlineAt > new DateTimeImmutable();
    }

    public function lockAndValidate(OwnerRef $owner, OwnerSnapshot $snapshot, LockedTransactionContext $transaction): LockedOwnerState|ExecutionBlocked
    {
        $transaction->assertConnection($this->connectionName());
        $row = $this->owner($owner, true);
        if ($row === null || !$this->validateSnapshot($owner, $snapshot)
            || new DateTimeImmutable($row->deadline) != $snapshot->deadlineAt) {
            return new ExecutionBlocked(BlockedReason::OwnerLost);
        }
        return new LockedOwnerState($owner, $snapshot->purpose, $snapshot->deadlineAt);
    }

    /** AI continuation of the CRM joint claim, under the same tenant binding and its own runtime role. */
    public function run(WireCall $call, callable $work, bool $readOnly = false): mixed
    {
        $principal = $call->context;
        if ($principal->scopeId === null || $principal->scopeMode !== ScopeMode::Scoped) {
            throw new WireError('tenant_scope_mismatch', 403, 'Company scope is required.');
        }
        $company = $principal->scopeId;
        foreach ($this->connections->getConnections() as $connection) {
            if (TransactionState::isOpen($connection)) {
                throw new LogicException('Construction egress requires an outermost transaction.');
            }
        }
        $db = $this->connection();
        $role = $db->getConfig('username');
        $database = $db->getDatabaseName();
        if (!in_array($role, ['ai_gateway_runtime', 'ai_gateway_worker'], true)
            || preg_match('/\Aacc_[0-9a-f]+\z/', $database) !== 1) {
            throw new LogicException('An AI tenant database and runtime role are required.');
        }
        PostgresIdentity::verify($db->getPdo(), $database, $role, restricted: true);
        if ($db->scalar("SELECT current_setting('server_version_num')::int / 10000", [], false) !== 19) {
            throw new LogicException('Construction egress requires PostgreSQL 19.');
        }
        $prefix = 'proxyma.policy.project_defaults.';
        $scope = new ScopeContext('flexcrm', $principal->accountId, $principal->incarnation, $company,
            $principal->scopeMode, [$company], $principal->actorId, $principal->activeRoleId,
            SchemaSearchPath::from(['ai', 'ai_agt', 'ai_pxm', 'ext', 'pg_temp']),
            activeRoleSlug: $principal->activeRoleSlug, scopeGucNoun: 'company',
            binding: new TenantBindingExpectation((string) config($prefix.'tenant_resource_ref'), $principal->incarnation,
                (string) config($prefix.'tenant_recovery_generation')), statementTimeoutMs: $call->deadline->statementTimeoutMs());

        return $readOnly ? TenantSqlTransaction::readOnly($db, $scope, $work) : TenantSqlTransaction::run($db, $scope, $work);
    }

    public function permit(Connection $db, OwnerRef $owner, string $permit, bool $lock = false): stdClass
    {
        $sql = <<<'SQL'
            SELECT p.*, o.profile_id, o.intent_hash, r.route_key, r.endpoint_id, r.revision AS route_revision,
                e.revision AS endpoint_revision, t.revision AS target_revision, t.canonical_origin, a.status AS attempt_status, p.expires_at <= clock_timestamp() AS expired
            FROM ai_pxm.pxm_permits p
            JOIN ai_pxm.pxm_operations o ON o.tenant_key = p.tenant_key AND o.id = p.operation_id
            JOIN ai_pxm.pxm_routes r ON r.tenant_key = p.tenant_key AND r.id = p.route_id
            JOIN ai_pxm.pxm_endpoints e ON e.tenant_key = p.tenant_key AND e.id = r.endpoint_id
            JOIN ai_pxm.pxm_targets t ON t.tenant_key = p.tenant_key AND t.id = p.target_id
            LEFT JOIN ai_pxm.pxm_attempts a ON a.tenant_key = p.tenant_key AND a.operation_id = p.operation_id AND a.permit_id = p.id
            WHERE p.tenant_key = ? AND p.id = ? AND o.id = ? AND o.owner_type = 'construction_submission'
                AND o.owner_token = ? AND r.enabled AND r.retired_at IS NULL AND t.retired_at IS NULL AND e.retired_at IS NULL
                AND e.protocol = 'https' AND e.host = 'gost-egress-gateway.internal' AND e.port = 443 AND e.credential_ref IS NULL
            SQL;
        return $db->selectOne($sql.($lock ? ' FOR UPDATE OF p NOWAIT FOR SHARE OF r, e, t NOWAIT' : ''),
            [$owner->tenantKey->value, $permit, $owner->ownerId, $owner->token()], false)
            ?? throw new WireError('submission_unavailable', 404, 'The authorized submission is unavailable.');
    }

    public function requireApproval(Connection $db, WireCall $call, OwnerRef $owner): void
    {
        $principal = $call->context;
        $approval = $db->selectOne(<<<'SQL'
            SELECT a.*
            FROM ai.ai_hitl_approval_overlays a
            JOIN ai_agt.confirmation_proofs cp ON cp.tenant_id = a.company_id::text AND cp.id = a.agentools_preview_id
            WHERE a.company_id = ? AND a.at1_idempotency_key = ? AND a.target_entity_id = ?
                AND a.target_entity_type = 'cns_external_submission' AND a.tool_canonical_name = 'construction.submit_external_package'
                AND a.required_domain_capability = 'cns.external.submit' AND a.preview_protocol = 'agentools'
                AND a.status = 'dispatching' AND a.proof_digest IS NOT NULL
                AND a.approver_actor_id = ? AND a.approver_active_role_id = ? AND a.approver_policy_epoch = ?
                AND a.expires_at > clock_timestamp() AND cp.expires_at > clock_timestamp()
            FOR SHARE OF a NOWAIT
            SQL, [$principal->scopeId, $owner->token(), $owner->ownerId, $principal->actorId,
                $principal->activeRoleId, $principal->policyEpoch], false);
        if ($approval === null) {
            throw new WireError('submission_approval_required', 403, 'The consumed HITL approval is required.');
        }
    }

    public function circuits(Connection $db, stdClass $row, bool $lock = false): array
    {
        $scopes = [
            'route' => ['route_id' => $row->route_id],
            'target' => ['target_id' => $row->target_id],
            'profile' => ['profile_id' => $row->profile_id],
            'route_target' => ['route_id' => $row->route_id, 'target_id' => $row->target_id],
        ];
        foreach ($scopes as $name => $keys) {
            $query = $db->table('ai_pxm.pxm_'.$name.'_health')->useWritePdo()->where($keys + ['tenant_key' => $row->tenant_key]);
            $scopes[$name] = ($lock ? $query->lock('FOR SHARE NOWAIT') : $query)->first()
                ?? (object) ['state' => 'unavailable'];
        }
        return $scopes;
    }

    private function owner(OwnerRef $owner, bool $lock = false): ?stdClass
    {
        $db = $this->connection();
        TenantSqlTransaction::assertSameBackend($db);
        if ($owner->ownerType !== 'construction_submission' || $owner->generation !== 1) {
            return null;
        }
        $query = $db->table('ai_pxm.pxm_operations')->useWritePdo()
            ->where('tenant_key', $owner->tenantKey->value)->where('id', $owner->ownerId)
            ->where('owner_type', $owner->ownerType)->where('owner_token', $owner->token())
            ->where('owner_generation', $owner->generation)->where('status', 'active')->whereNull('revoked_at')
            ->whereRaw('deadline > clock_timestamp()');
        return ($lock ? $query->lock('FOR UPDATE NOWAIT') : $query)->first();
    }
}
