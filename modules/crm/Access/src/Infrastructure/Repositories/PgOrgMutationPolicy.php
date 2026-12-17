<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Access\Infrastructure\Repositories;

use FlexCrm\Modules\Access\Domain\Problems\AccessControlProblems;
use FlexChassis\Kernel\Database\ScopedDatabasePort;
use FlexCrm\Modules\Organization\Contracts\OrgMutationPolicy;

final readonly class PgOrgMutationPolicy implements OrgMutationPolicy
{
    public function __construct(private ScopedDatabasePort $database) {}

    public function assertMutationAllowed(
        string $accountId,
        string $companyId,
        string $actorId,
        string $roleId,
        int $accessEpoch,
        int $roleRevision,
        int $sessionEpoch,
    ): void {
        $scope = $this->database->scope();
        if ($scope->accountId !== $accountId || $scope->scopeId !== $companyId || $scope->actorId !== $actorId) {
            throw AccessControlProblems::fromCode('tenant_scope_mismatch', 403);
        }
        $db = $this->database->connection();
        if ($sessionEpoch === 0) {
            // A lagging or missing authority is not evidence that the pinned invitation was revoked.
            if ($scope->activeRoleId !== $roleId || $roleRevision < 1 || $accessEpoch < 1) {
                throw AccessControlProblems::fromCode('authorization_changed', 409);
            }
            $fence = $db->selectOne(<<<'SQL'
                SELECT f.access_epoch
                  FROM access.acc_epoch_fence f
                 WHERE f.principal_type = 'user' AND f.principal_id = ? AND f.company_id = ?
                FOR SHARE OF f NOWAIT
                SQL, [$actorId, $companyId], false);
            if ($fence === null || (int) $fence->access_epoch < $accessEpoch) {
                throw AccessControlProblems::fromCode('authorization_changed', 409, retryable: true);
            }
            if ((int) $fence->access_epoch > $accessEpoch) {
                throw AccessControlProblems::fromCode('authorization_changed', 409);
            }
            $role = $db->selectOne(<<<'SQL'
                SELECT r.role_revision, r.code, r.is_archived, r.deleted_at
                  FROM access.acc_roles r
                 WHERE r.id = ? AND r.azguard_panel = 'crm' AND (r.company_id IS NULL OR r.company_id = ?)
                FOR SHARE OF r NOWAIT
                SQL, [$roleId, $companyId], false);
            if ($role === null || (int) $role->role_revision < $roleRevision) {
                throw AccessControlProblems::fromCode('authorization_changed', 409, retryable: true);
            }
            if ((int) $role->role_revision > $roleRevision || $role->code !== $scope->activeRoleSlug
                || $role->is_archived || $role->deleted_at !== null) {
                throw AccessControlProblems::fromCode('authorization_changed', 409);
            }
            // A principal may have multiple assignments for this role in different departments.
            $assignment = $db->selectOne(<<<'SQL'
                SELECT a.revoked_at IS NULL
                    AND (a.expires_at IS NULL OR a.expires_at > pg_catalog.statement_timestamp()) AS active
                  FROM access.acc_user_role_assignments a
                 WHERE a.principal_type = 'user' AND a.principal_id = ? AND a.company_id = ? AND a.role_id = ?
                 ORDER BY active DESC, a.id LIMIT 1
                FOR SHARE OF a NOWAIT
                SQL, [$actorId, $companyId, $roleId], false);
            if ($assignment === null || !$assignment->active) {
                throw AccessControlProblems::fromCode('authorization_changed', 409, retryable: $assignment === null);
            }

            return;
        }
        $row = $db->selectOne(<<<'SQL'
            SELECT f.access_epoch, r.role_revision, r.is_archived, r.deleted_at
              FROM access.acc_epoch_fence f
              JOIN access.acc_roles r ON r.id = ?
             WHERE f.principal_type = 'user' AND f.principal_id = ? AND f.company_id = ?
               AND r.azguard_panel = 'crm'
               AND (r.company_id IS NULL OR r.company_id = f.company_id)
            FOR SHARE OF f NOWAIT
            SQL, [$roleId, $actorId, $companyId], false);
        if ($row === null
            || (int) $row->access_epoch !== $accessEpoch
            || (bool) $row->is_archived
            || $row->deleted_at !== null
            || ($roleRevision > 0 && (int) $row->role_revision !== $roleRevision)) {
            throw AccessControlProblems::fromCode('authorization_changed', 409, retryable: true);
        }
        if ($sessionEpoch > 0) {
            $session = $db->selectOne(<<<'SQL'
                SELECT 1
                  FROM access.acc_active_role_sessions s
                  JOIN access.acc_user_role_assignments a ON a.id = s.assignment_id
                 WHERE s.company_id = ? AND s.principal_type = 'user' AND s.principal_id = ?
                   AND s.active_role_id = ? AND s.session_epoch = ?
                   AND s.invalidated_at IS NULL AND a.revoked_at IS NULL
                   AND (s.expires_at IS NULL OR s.expires_at > pg_catalog.statement_timestamp())
                   AND (a.expires_at IS NULL OR a.expires_at > pg_catalog.statement_timestamp())
                FOR SHARE OF s, a NOWAIT
                SQL, [$companyId, $actorId, $roleId, $sessionEpoch], false);
            if ($session === null) {
                throw AccessControlProblems::fromCode('authorization_changed', 409, retryable: true);
            }
        }
    }
}
