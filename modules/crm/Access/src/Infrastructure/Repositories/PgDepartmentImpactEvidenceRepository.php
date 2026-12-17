<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Access\Infrastructure\Repositories;

use FlexCrm\Modules\Access\Infrastructure\AzGuard\FlexCrmAccessContext;
use Illuminate\Database\Connection;

/** Only Access-owned facts. All queries share the Organization writer and its snapshot. */
final readonly class PgDepartmentImpactEvidenceRepository
{
    /** @return list<object> */
    public function sessions(Connection $db, string $company, array $users): array
    {
        $rows = $db->table('access.acc_active_role_sessions as s')->useWritePdo()
            ->join('access.acc_user_role_assignments as a', 'a.id', '=', 's.assignment_id')
            ->join('access.acc_roles as r', 'r.id', '=', 's.active_role_id')
            ->join('access.acc_epoch_fence as f', static fn ($join) => $join
                ->on('f.principal_type', 's.principal_type')->on('f.principal_id', 's.principal_id')
                ->on('f.company_id', 's.company_id'))
            ->where('s.company_id', $company)->where('s.principal_type', 'user')->whereIn('s.principal_id', $users)
            ->whereNull('s.invalidated_at')->whereNull('a.revoked_at')
            ->whereRaw('(s.expires_at IS NULL OR s.expires_at > pg_catalog.statement_timestamp())')
            ->whereRaw('(a.expires_at IS NULL OR a.expires_at > pg_catalog.statement_timestamp())')
            ->whereColumn('a.role_id', 's.active_role_id')->whereColumn('a.company_id', 's.company_id')
            ->whereColumn('a.principal_id', 's.principal_id')->whereColumn('a.principal_type', 's.principal_type')
            ->orderBy('s.principal_id')->orderBy('s.active_role_id')->orderBy('s.id')
            ->lock('FOR SHARE OF f, s, a, r NOWAIT')
            ->get(['s.id', 's.channel', 's.principal_id', 's.session_key', 's.session_epoch', 's.bound_role_revision',
                's.active_role_id', 's.assignment_id', 'a.department_id', 'r.code', 'r.role_revision',
                'r.is_archived', 'r.deleted_at', 'r.company_id', 'r.azguard_panel', 'f.access_epoch', 'f.org_scope_epoch'])
            ->all();
        foreach ($rows as $row) {
            if ($row->is_archived || $row->deleted_at !== null || $row->azguard_panel !== 'crm'
                || ($row->company_id !== null && $row->company_id !== $company)
                || (int) $row->bound_role_revision !== (int) $row->role_revision) {
                throw FlexCrmAccessContext::inactive();
            }
        }

        return $rows;
    }

    /** @return array<string,array<string,array>> */
    public function grants(Connection $db, string $company, array $roleIds): array
    {
        $rows = $db->table('access.acc_role_permissions')->useWritePdo()
            ->whereIn('role_id', $roleIds)->where(static fn ($q) => $q->whereNull('company_id')->orWhere('company_id', $company))
            ->orderBy('role_id')->orderBy('permission_key')->lock('FOR SHARE NOWAIT')
            ->get(['role_id', 'permission_key', 'effect', 'data_scope', 'stage_scope_json', 'field_policy_json', 'condition_json']);
        $grants = [];
        foreach ($rows as $row) {
            $grants[$row->role_id][$row->permission_key] = [
                'role_id' => $row->role_id, 'effect' => $row->effect, 'data_scope' => $row->data_scope,
                'stage_scope' => json_decode($row->stage_scope_json ?? '{}', true, flags: JSON_THROW_ON_ERROR | JSON_BIGINT_AS_STRING),
                'field_policy' => json_decode($row->field_policy_json, true, flags: JSON_THROW_ON_ERROR | JSON_BIGINT_AS_STRING),
                'condition' => json_decode($row->condition_json ?? '{}', true, flags: JSON_THROW_ON_ERROR | JSON_BIGINT_AS_STRING),
            ];
        }

        return $grants;
    }

    public function groups(Connection $db, string $company, array $users): array
    {
        return $db->table('access.acc_node_ancestors')->useWritePdo()
            ->where('company_id', $company)->where('resource_type', 'group_membership')
            ->where('depth', 1)->whereIn('descendant_id', $users)
            ->orderBy('descendant_id')->orderBy('ancestor_id')->lock('FOR SHARE NOWAIT')
            ->get(['descendant_id', 'ancestor_id'])->groupBy('descendant_id')
            ->map(static fn ($rows): array => $rows->pluck('ancestor_id')->all())->all();
    }

    public function acl(Connection $db, string $company, string $type, array $ids): array
    {
        return $db->table('access.acc_resource_acls')->useWritePdo()
            ->where('company_id', $company)->where('resource_type', $type)->whereIn('resource_id', $ids)
            ->orderBy('resource_id')->orderBy('id')->lock('FOR SHARE NOWAIT')
            ->select(['resource_id', 'subject_type', 'subject_id', 'access_level'])
            ->selectRaw('(expires_at IS NULL OR expires_at > pg_catalog.statement_timestamp()) AS active, updated_at::text AS revision')
            ->get()->groupBy('resource_id')->map(static fn ($rows): array => $rows->all())->all();
    }
}
