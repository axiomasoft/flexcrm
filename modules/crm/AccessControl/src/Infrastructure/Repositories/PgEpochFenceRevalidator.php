<?php

declare(strict_types=1);

namespace FlexCrm\Modules\AccessControl\Infrastructure\Repositories;

use FlexChassis\Wire\Server\PolicyEpochDriftException;
use FlexChassis\Wire\WireError;
use FlexCrm\Modules\AccessControl\Application\Ports\EpochFenceRevalidatorPort;
use FlexCrm\Modules\AccessControl\Contracts\PreparedAuthorization;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\QueryException;
use PDO;

final class PgEpochFenceRevalidator implements EpochFenceRevalidatorPort
{
    public function revalidate(PreparedAuthorization $auth, object $db, bool $wire = false): void
    {
        assert($db instanceof ConnectionInterface);
        $pdo = $db->getRawPdo();
        if ($db !== $auth->connection || $db->transactionLevel() < 1 || !$pdo instanceof PDO || !$pdo->inTransaction()) {
            $this->stale($wire);
        }
        $lockSuffix = $wire ? ' NOWAIT' : '';
        try {
            $row = $db->selectOne(<<<SQL
                SELECT access_epoch, org_scope_epoch FROM access.acc_epoch_fence
                WHERE principal_type = ? AND principal_id = ? AND company_id = ?
                  AND (SELECT pg_catalog.current_setting('flexcrm.account_id', true)) = ?
                  AND (SELECT pg_catalog.current_setting('flexcrm.company_id', true)) = ?
                  AND (SELECT pg_catalog.current_setting('flexcrm.actor_id', true)) = ?
                  AND (SELECT pg_catalog.current_setting('flexcrm.active_role_id', true)) = ?
                  AND (SELECT pg_catalog.current_setting('flexcrm.active_role_slug', true)) = ?
                FOR SHARE{$lockSuffix}
                SQL, [
                $auth->principalType, $auth->principalId, $auth->companyId, $auth->accountId,
                $auth->companyId, $auth->actorId, $auth->activeRoleId, $auth->activeRoleSlug,
            ], false);
            if ($row === null || (int) $row->access_epoch !== $auth->accessEpoch || (int) $row->org_scope_epoch !== $auth->orgScopeEpoch) {
                $this->stale($wire);
            }
            $bindingIsCurrent = $db->selectOne(<<<SQL
                SELECT 1 FROM access.acc_active_role_sessions s
                JOIN access.acc_roles r ON r.id = s.active_role_id
                JOIN access.acc_user_role_assignments a ON a.id = s.assignment_id
                JOIN org.org_tree_meta h ON h.id = 1
                JOIN org.org_users u ON u.id = ? AND u.status = 'active' AND u.deleted_at IS NULL
                    AND u.seat_state IN ('active', ?)
                WHERE s.id = ? AND s.session_epoch = ? AND a.id = ? AND s.principal_type = ? AND s.principal_id = ?
                  AND s.company_id = ? AND r.id = ? AND r.role_revision = ? AND r.code = ? AND r.azguard_panel = 'crm'
                  AND (r.company_id IS NULL OR r.company_id = s.company_id)
                  AND s.invalidated_at IS NULL AND a.revoked_at IS NULL AND r.deleted_at IS NULL AND NOT r.is_archived
                  AND (s.expires_at IS NULL OR s.expires_at > pg_catalog.statement_timestamp())
                  AND (a.expires_at IS NULL OR a.expires_at > pg_catalog.statement_timestamp())
                  AND h.hierarchy_epoch = ?
                  AND NOT EXISTS (SELECT 1 FROM org.org_entitlement_cache e WHERE e.account_id = ? AND e.policy_epoch > ?)
                FOR SHARE OF u{$lockSuffix}
                SQL, [
                $auth->actorId, $auth->mutation ? 'active' : 'frozen_over_quota', $auth->sessionId,
                $auth->sessionEpoch, $auth->assignmentId, $auth->principalType, $auth->principalId,
                $auth->companyId, $auth->activeRoleId, $auth->roleRevision, $auth->activeRoleSlug,
                $auth->hierarchyEpoch, $auth->accountId, $auth->policyEpoch,
            ], false);
            if ($db->getRawPdo() !== $pdo || !$pdo->inTransaction() || $bindingIsCurrent === null) {
                $this->stale($wire);
            }
            $this->lockDepartmentRoots($auth, $db, $wire);
        } catch (QueryException $error) {
            if ($wire && ($error->errorInfo[0] ?? null) === '55P03') {
                $this->stale(true);
            }
            throw $error;
        }
    }

    private function lockDepartmentRoots(PreparedAuthorization $auth, ConnectionInterface $db, bool $wire): void
    {
        $roots = $auth->departmentPlan['roots'] ?? [];
        if ($roots === []) {
            return;
        }
        $lockSuffix = $wire ? ' NOWAIT' : '';
        $query = $db->table('org.org_departments as d')->useWritePdo()
            ->where('d.company_id', $auth->companyId)->whereNull('d.deleted_at')
            ->whereRaw('d.id = ANY(?::uuid[])', ['{'.implode(',', $roots).'}'])->orderBy('d.id');
        $filter = $auth->departmentPlan['membership_filter'];
        if ($filter === null) {
            $query->lock('FOR SHARE OF d'.$lockSuffix);
        } else {
            $query->join('org.org_department_members as m', static fn ($join) => $join
                ->on('m.department_id', 'd.id')->on('m.company_id', 'd.company_id'))
                ->where('m.user_id', $auth->actorId)->lock('FOR SHARE OF d, m'.$lockSuffix);
            match ($filter) {
                'lead_only' => $query->whereIn('m.role', ['head', 'deputy']),
                'primary_only' => $query->where('m.is_primary', true),
                'any_membership' => $query,
            };
        }
        if ($query->pluck('d.id')->all() !== $roots) {
            $this->stale($wire);
        }
    }

    private function stale(bool $wire): never
    {
        throw $wire
            ? new PolicyEpochDriftException()
            : new WireError('authorization_stale_revoked', 403, 'The prepared authorization is no longer current.');
    }
}
