<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Access\Infrastructure\Repositories;

use FlexChassis\Runtime\Tenancy\TenantRefBridge;
use FlexCrm\Modules\Access\Infrastructure\AzGuard\FlexCrmAccessContext;
use FlexCrm\Modules\Access\Infrastructure\AzGuard\PreResolvedOrgScopeCompiler;
use Illuminate\Database\ConnectionInterface;

final readonly class PgActiveSessionSnapshotRepository
{
    /** @return array<string, mixed> */
    public function fetchVersionHeader(ConnectionInterface $db, array $claims, int $policyEpoch): array
    {
        $session = $db->selectOne(<<<'SQL'
            SELECT s.id AS session_id, s.session_epoch, a.id AS assignment_id, a.department_id,
                   r.role_revision, f.access_epoch, f.org_scope_epoch, h.hierarchy_epoch, u.seat_state,
                   LEAST(a.expires_at, s.expires_at) AS expires_at,
                   (SELECT policy_epoch FROM org.org_entitlement_cache WHERE account_id = ?) AS cached_policy_epoch,
                   pg_catalog.current_setting('flexcrm.visible_company_ids') AS visible_companies,
                   org.resolve_visible_companies(u.id, s.company_id, 'holding_subtree')::text AS subtree_companies
            FROM access.acc_active_role_sessions s
            JOIN access.acc_user_role_assignments a ON a.id = s.assignment_id
                AND (a.company_id, a.principal_type, a.principal_id, a.role_id)
                  = (s.company_id, s.principal_type, s.principal_id, s.active_role_id)
            JOIN access.acc_roles r ON r.id = s.active_role_id
            JOIN org.org_users u ON u.id = ? AND u.status = 'active' AND u.deleted_at IS NULL AND u.seat_state <> 'deactivated'
            JOIN access.acc_epoch_fence f ON (f.principal_type, f.principal_id, f.company_id)
                 = (s.principal_type, s.principal_id, s.company_id)
            CROSS JOIN org.org_tree_meta h
            WHERE s.account_id = ? AND s.bound_company_id = s.company_id AND s.user_id = s.principal_id
              AND s.bound_role_revision = r.role_revision AND r.account_id = s.account_id
              AND s.session_key = ? AND s.channel = ? AND s.principal_type = ? AND s.principal_id = ? AND s.company_id = ?
              AND s.active_role_id = ? AND r.code = ? AND r.azguard_panel = 'crm' AND h.id = 1
              AND (r.company_id IS NULL OR r.company_id = s.company_id)
              AND s.invalidated_at IS NULL AND a.revoked_at IS NULL AND r.deleted_at IS NULL AND NOT r.is_archived
              AND (s.expires_at IS NULL OR s.expires_at > pg_catalog.statement_timestamp())
              AND (a.expires_at IS NULL OR a.expires_at > pg_catalog.statement_timestamp())
            SQL, [
            $claims['account_id'], $claims['actor_id'], $claims['account_id'], $claims['session_key'], $claims['channel'], $claims['principal_type'],
            $claims['principal_id'], $claims['company_id'], $claims['active_role_id'], $claims['active_role_slug'],
        ], false);
        if ($session === null || (int) $session->session_epoch !== $claims['session_epoch']
            || (int) $session->role_revision !== $claims['role_revision']
            || (int) $session->access_epoch !== $claims['access_epoch']
            || (int) $session->hierarchy_epoch !== $claims['hierarchy_epoch']
            || ($session->cached_policy_epoch !== null && (int) $session->cached_policy_epoch > $policyEpoch)) {
            throw FlexCrmAccessContext::inactive();
        }

        $visible = self::companyIds($session->visible_companies);
        $subtree = self::companyIds($session->subtree_companies ?? '{}');

        return [
            'versions' => [
                'session_id' => $session->session_id, 'assignment_id' => $session->assignment_id,
                'role_revision' => (int) $session->role_revision, 'session_epoch' => (int) $session->session_epoch,
                'access_epoch' => (int) $session->access_epoch, 'org_scope_epoch' => (int) $session->org_scope_epoch,
                'hierarchy_epoch' => (int) $session->hierarchy_epoch, 'policy_epoch' => $policyEpoch,
                'expires_at' => $session->expires_at,
                'seat_state' => $session->seat_state,
                'visible_companies' => $visible,
                'subtree_companies' => array_values(array_intersect($subtree, $visible)),
            ],
            'department_id' => $session->department_id,
        ];
    }

    /** @return array{permissions: array<string, array<string, mixed>>, departments: array<string, mixed>} */
    public function fetchPermissionsAndDepartments(ConnectionInterface $db, array $claims, ?string $departmentPin): array
    {
        $permissions = [];
        foreach ($db->select(<<<'SQL'
            SELECT permission_key, effect, data_scope, stage_scope_json, field_policy_json, condition_json
            FROM access.acc_role_permissions WHERE role_id = ? AND (company_id = ? OR company_id IS NULL)
            SQL, [$claims['active_role_id'], $claims['company_id']], false) as $row) {
            $permissions[$row->permission_key] = [
                'role_id' => $claims['active_role_id'],
                'effect' => $row->effect,
                'data_scope' => $row->data_scope,
                'stage_scope' => self::decodePolicy($row->stage_scope_json),
                'field_policy' => self::decodePolicy($row->field_policy_json),
                'condition' => self::decodePolicy($row->condition_json),
            ];
        }

        return [
            'permissions' => $permissions,
            'departments' => PreResolvedOrgScopeCompiler::resolve($db, $claims, $departmentPin, $permissions),
        ];
    }

    /** @return list<string> */
    private static function companyIds(string $ids): array
    {
        $ids = $ids === '{}' ? [] : explode(',', substr($ids, 1, -1));
        if (array_filter($ids, TenantRefBridge::isUuidV7(...)) !== $ids) {
            throw FlexCrmAccessContext::inactive();
        }
        sort($ids, SORT_STRING);

        return $ids;
    }

    private static function decodePolicy(?string $value): array
    {
        if ($value === null) {
            return [];
        }
        $decoded = json_decode($value, true, flags: JSON_THROW_ON_ERROR | JSON_BIGINT_AS_STRING);
        if (!is_array($decoded)) {
            throw FlexCrmAccessContext::inactive();
        }

        return $decoded;
    }
}
