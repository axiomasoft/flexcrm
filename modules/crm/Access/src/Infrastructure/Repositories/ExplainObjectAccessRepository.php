<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Access\Infrastructure\Repositories;

use FlexCrm\Modules\Organization\Contracts\MemberAuthority;
use FlexChassis\Kernel\Identifiers\UuidV7;
use FlexChassis\Kernel\Scope\ScopeMode;
use FlexChassis\Wire\Jcs\JcsCanonicalizer;
use FlexCrm\Modules\Access\Application\Data\AccessEvaluationContext;
use FlexCrm\Modules\Access\Application\Ports\AccessAuthorityQuery;
use FlexCrm\Modules\Access\Application\Ports\ResourceAclRepository;
use FlexCrm\Modules\Access\Application\Ports\RoleAssignmentRepository;
use FlexCrm\Modules\Access\Application\Ports\RoleRepository;
use FlexCrm\Modules\Access\Application\Services\ResourceGrantMatcher;
use FlexCrm\Modules\Access\Contracts\FieldPolicyMode;
use FlexCrm\Modules\Access\Contracts\PreparedAuthorization;
use FlexCrm\Modules\Access\Contracts\ResolvedFieldPolicy;
use FlexCrm\Modules\Access\Domain\Problems\AccessControlProblems;
use FlexCrm\Modules\Access\Infrastructure\Persistence\PgEpochFenceRepository;
use Illuminate\Contracts\Encryption\Encrypter;

final readonly class ExplainObjectAccessRepository
{
    public function __construct(
        private AccessAuthorityQuery $authority,
        private ResourceAclRepository $resources,
        private RoleRepository $roles,
        private RoleAssignmentRepository $assignments,
        private Encrypter $encryption,
    ) {}

    public function subject(object $db, PreparedAuthorization $auth, string $user): object
    {
        return $db->table('org.org_company_members as m')->join('org.org_users as u', 'u.id', '=', 'm.user_id')
            ->join('access.acc_epoch_fence as f', static fn ($join) => $join->on('f.principal_id', '=', 'm.user_id')->on('f.company_id', '=', 'm.company_id'))
            ->where('f.principal_type', 'user')->where('m.company_id', $auth->companyId)->where('m.user_id', $user)
            ->whereNull('m.deleted_at')->whereNull('u.deleted_at')->where('u.status', 'active')
            ->whereIn('u.seat_state', ['active', 'frozen_over_quota'])
            ->lock('FOR SHARE OF m, f NOWAIT')->first(['u.id', 'u.seat_state', 'f.access_epoch'])
            ?? throw AccessControlProblems::fromCode('resource_not_found', 404);
    }

    public function role(object $db, PreparedAuthorization $auth, string $role): object
    {
        return $this->roles->findRole($db, $auth->companyId, $role, true);
    }

    public function context(AccessEvaluationContext $actor, object $subject, object $role): AccessEvaluationContext
    {
        return new AccessEvaluationContext(
            $actor->accountId, $actor->incarnation, $actor->companyId, ScopeMode::Scoped, $subject->id,
            $role->id, $role->code, (int) $role->role_revision, $actor->policyEpoch, $subject->access_epoch, $actor->orgEpoch,
        );
    }

    public function assigned(object $db, PreparedAuthorization $auth, string $user, string $role, string $selected): ?object
    {
        return array_find($this->assignments($db, $auth, $user, $role),
            static fn (object $row): bool => $row->active && $row->id === $selected);
    }

    private function assignments(object $db, PreparedAuthorization $auth, string $user, string $role): array
    {
        return $db->table('access.acc_user_role_assignments')
            ->where('company_id', $auth->companyId)->where('principal_type', 'user')->where('principal_id', $user)
            ->where('role_id', $role)->whereNull('revoked_at')->orderBy('id')->lock('FOR SHARE NOWAIT')
            ->select(['id', 'department_id', 'origin', 'is_default', 'expires_at', 'updated_at', 'granted_by_principal_id'])
            ->selectRaw('(expires_at IS NULL OR expires_at > pg_catalog.clock_timestamp()) AS active')->get()->all();
    }

    /** Evaluate only the active company, retaining the operator's tenant GUCs and RLS. */
    public function matches(object $db, AccessEvaluationContext $context, ?string $pin, array $check, array $grant): bool
    {
        $company = $context->companyId;
        $type = $check['resource_type'];
        $id = $check['resource_id'];
        $resources = $this->resources->fetchResources($db, $type, [$id], $context->actorId);
        $rows = array_filter($resources[$id] ?? [], static fn (object $row): bool => $row->company_id === $company);
        if ($rows === []) {
            return false;
        }
        $resources = [$id => $rows];
        $acl = $this->resources->fetchAclRows($db, $type, [$id]);
        $groups = $this->resources->fetchActorGroupsByCompany($db, $context->actorId, ResourceGrantMatcher::collectGroupIds($acl, $resources));
        $plans = $this->authority->resolveDepartmentPlans($db, $context, $pin, [$check['capability'] => $grant]);
        $departments = $this->resources->fetchResourceDepartments($db, $type, $resources, [$id]);
        $ancestors = $this->authority->fetchDepartmentAncestors($db, $company, $departments[$company.':'.$id] ?? []);
        $result = [];
        ResourceGrantMatcher::applyResourceDecisions(
            $context, ScopeMode::Scoped, [$company], $type, ['one' => ['grant' => $grant] + $check],
            $resources, $acl, $this->resources->fetchActorDepartmentsByCompany($db, $context->actorId), $groups,
            $plans, [$company], $departments, $ancestors, $result,
        );

        return $result['one']['allowed'];
    }

    public function assertVisible(
        object $db, AccessEvaluationContext $actor, ?string $pin, array $matrix, string $capability, string $type, string $id,
    ): void {
        if (!$this->visible($db, $actor, $pin, $matrix, $capability, $type, $id)) {
            throw AccessControlProblems::fromCode('resource_not_found', 404);
        }
    }

    private function visible(
        object $db, AccessEvaluationContext $actor, ?string $pin, array $matrix, string $capability, string $type, string $id,
    ): bool {
        $grant = $matrix[$capability] ?? null;
        $check = ['capability' => $capability, 'resource_type' => $type, 'resource_id' => $id, 'field' => 'id'];

        return $grant !== null && $grant['effect'] === 'allow'
            && ResolvedFieldPolicy::resolve(['id'], $grant['field_policy'])->mode('id')->covers(FieldPolicyMode::ReadOnly)
            && $this->matches($db, $actor, $pin, $check, $grant);
    }

    public function lockChange(object $db, PreparedAuthorization $auth, string $user): void
    {
        // Organization serializes seat freezes on seed 0 and its three seat/removal routines on 6101.
        // Locking another user's row FOR SHARE would apply the self-only UPDATE policy.
        foreach ([0, 6101] as $seed) {
            if (!$db->scalar('SELECT pg_catalog.pg_try_advisory_xact_lock(pg_catalog.hashtextextended(?, ?))',
                ['org:member-removal:'.$auth->accountId, $seed], false)) {
                throw AccessControlProblems::fromCode('command_in_progress', 409, retryable: true);
            }
        }
        if (!$this->assignments->tryLockUserAccess($db, $user)
            || !$db->scalar('SELECT pg_catalog.pg_try_advisory_xact_lock(pg_catalog.hashtextextended(?, 6201))',
                ['acc:owner_lockout:'.$auth->companyId], false)) {
            throw AccessControlProblems::fromCode('command_in_progress', 409, retryable: true);
        }
        // Row locks alone cannot fence a previously absent ACL, share or membership.
        $db->statement('LOCK TABLE access.acc_resource_acls, access.acc_entity_shares, access.acc_node_ancestors,
            org.org_department_members IN SHARE MODE NOWAIT');
    }

    public function protectAdministrator(object $db, PreparedAuthorization $auth, object $role, object $assignment): void
    {
        if ($assignment->revoked_at !== null || !$role->is_system
            || !in_array($role->code, [MemberAuthority::OWNER_ROLE, MemberAuthority::ADMIN_ROLE, 'system_account_owner', 'system_company_admin'], true)) {
            return;
        }
        $owners = [MemberAuthority::OWNER_ROLE, 'system_account_owner'];
        $codes = in_array($role->code, $owners, true) ? $owners : [...$owners, MemberAuthority::ADMIN_ROLE, 'system_company_admin'];
        $other = $db->table('access.acc_user_role_assignments as a')
            ->join('access.acc_roles as r', 'r.id', '=', 'a.role_id')
            ->join('org.org_company_members as m', static fn ($join) => $join
                ->on('m.user_id', '=', 'a.principal_id')->on('m.company_id', '=', 'a.company_id'))
            ->join('org.org_users as u', 'u.id', '=', 'a.principal_id')
            ->where('a.company_id', $auth->companyId)->where('a.principal_type', 'user')->where('a.id', '<>', $assignment->id)
            ->whereNull('a.revoked_at')->whereNull('a.expires_at')->whereNull('a.department_id')
            ->whereNull('m.deleted_at')->whereNull('u.deleted_at')->where('u.status', 'active')->where('u.seat_state', 'active')
            ->whereIn('r.code', $codes)->where('r.is_system', true)->where('r.azguard_panel', 'crm')
            ->whereNull('r.deleted_at')->where('r.is_archived', false)
            ->lock('FOR SHARE OF a, m NOWAIT')->first(['a.id']);
        if ($other === null) {
            throw AccessControlProblems::fromCode('lockout_prevented_last_company_owner', 403);
        }
    }

    /** @return array{object, object, AccessEvaluationContext, ?string, array} */
    public function admit(object $db, PreparedAuthorization $auth, string $user, ?string $department, array $permissions): array
    {
        foreach (['id', 'principal_id', 'role_id', ...($department === null ? [] : ['department_id'])] as $field) {
            if (!$auth->fields->mode($field)->covers(FieldPolicyMode::ReadOnly)) {
                throw AccessControlProblems::fromCode('authorization_denied', 403);
            }
        }
        $company = $auth->companyId;
        $binding = $db->selectOne('SELECT resource_ref, incarnation, recovery_generation FROM public.tenant_binding WHERE singleton', [], false);
        if (!$binding || $binding->resource_ref !== 'account:'.$auth->accountId) {
            throw AccessControlProblems::fromCode('tenant_scope_mismatch', 403);
        }
        $actor = new AccessEvaluationContext(
            $auth->accountId, $binding->incarnation, $company, ScopeMode::Scoped, $auth->actorId, $auth->activeRoleId,
            $auth->activeRoleSlug, $auth->roleRevision, $auth->policyEpoch, $auth->accessEpoch, $auth->hierarchyEpoch,
        );
        $actorAssignment = $this->assignments->findAssignment($db, $company, $auth->assignmentId, false);
        $matrix = array_intersect_key($this->roles->matrix($db, $auth->activeRoleId), array_flip($permissions));
        $this->assertVisible($db, $actor, $actorAssignment->department_id, $matrix, 'org.member.view', 'org_user', $user);
        if ($department !== null) {
            $this->assertVisible($db, $actor, $actorAssignment->department_id, $matrix, 'org.department.view', 'org_department', $department);
        }
        $subject = $db->table('org.org_users')->where('id', $user)->whereNull('deleted_at')->where('status', 'active')
            ->whereIn('seat_state', ['active', 'frozen_over_quota'])->first(['id', 'seat_state'])
            ?? throw AccessControlProblems::fromCode('resource_not_found', 404);
        $this->assignments->assertActiveMemberAndDepartment($db, $company, $user, $department);

        return [$binding, $subject, $actor, $actorAssignment->department_id, $matrix];
    }

    public function forecast(
        object $db, PreparedAuthorization $auth, array $visibility, string $change, string $user, object $role,
        ?string $department, bool $isDefault, ?string $assignmentId = null,
    ): array {
        $company = $auth->companyId;
        [$binding, $subject, $actor, $pin, $visibleMatrix] = $visibility;
        $assignments = $this->assignments($db, $auth, $user, $role->id);
        $current = null;
        $remaining = [];
        foreach ($assignments as $row) {
            if ($row->department_id === $department) {
                $current = $row;
            } elseif ($row->active && ($row->department_id === null
                || $this->visible($db, $actor, $pin, $visibleMatrix, 'org.department.view', 'org_department', $row->department_id))) {
                $remaining['assignment'] = true;
            }
        }
        if (($change === 'grant') !== ($current === null) || ($assignmentId !== null && $assignmentId !== $current?->id)) {
            throw AccessControlProblems::fromCode('assignment_changed', 412);
        }
        if ($current !== null) {
            $this->protectAdministrator($db, $auth, $role, (object) ['id' => $current->id, 'revoked_at' => null]);
        }
        $epochs = $db->table('access.acc_epoch_fence')->where('company_id', $company)->where('principal_type', 'user')
            ->where('principal_id', $user)->lock('FOR SHARE NOWAIT')->first(['access_epoch', 'org_scope_epoch']);
        $vector = $db->table('access.acc_subject_epochs')->where('account_id', $auth->accountId)->where('actor_id', $user)
            ->lock('FOR SHARE NOWAIT')->first(['rev_epoch', 'role_epoch', 'app_seat_epoch']);
        $members = $db->table('org.org_department_members as m')->join('org.org_departments as d', static fn ($join) =>
            $join->on('d.company_id', '=', 'm.company_id')->on('d.id', '=', 'm.department_id'))
            ->where('m.company_id', $company)->where('m.user_id', $user)->whereNull('d.deleted_at')
            ->orderBy('m.department_id')->lock('FOR SHARE OF m, d NOWAIT')
            ->get(['m.department_id', 'm.role', 'm.is_primary', 'd.path'])->all();
        $groups = $db->table('access.acc_node_ancestors')->where('company_id', $company)->where('resource_type', 'group_membership')
            ->where('descendant_id', $user)->where('depth', 1)->orderBy('ancestor_id')->pluck('ancestor_id')->all();
        $departments = array_column($members, 'department_id');
        // The grantee column stores three different representations. Cast only subtree rows to ltree.
        $shares = $db->select(<<<'SQL'
            SELECT id, resource_ref, permission_keys, grantee_kind, grantee_id, expires_at, created_by,
                   (expires_at IS NULL OR expires_at > pg_catalog.clock_timestamp()) AS active
              FROM access.acc_entity_shares
             WHERE account_id = ? AND company_id = ? AND CASE grantee_kind
                 WHEN 'user' THEN grantee_id = ?
                 WHEN 'project_group' THEN grantee_id = ANY(?::text[])
                 WHEN 'dept_subtree' THEN EXISTS (
                     SELECT FROM pg_catalog.unnest(?::ext.ltree[]) AS paths(path)
                      WHERE paths.path OPERATOR(ext.<@) grantee_id::ext.ltree
                 )
                 ELSE false END
             ORDER BY id
            SQL, [$auth->accountId, $company, $user, '{'.implode(',', $groups).'}',
                '{'.implode(',', array_column($members, 'path')).'}'], false);
        $acls = $db->table('access.acc_resource_acls')->where('company_id', $company)
            ->whereIn('subject_id', [$user, $role->id, ...$departments, ...$groups])->orderBy('id')
            ->select(['id', 'resource_id', 'resource_type', 'access_level', 'subject_type', 'subject_id', 'updated_at', 'expires_at'])
            ->selectRaw('(expires_at IS NULL OR expires_at > pg_catalog.clock_timestamp()) AS active')->get()->all();
        foreach ($shares as $share) {
            [$type, $id] = array_pad(explode(':', $share->resource_ref, 2), 2, null);
            $prefix = ResourceGrantMatcher::RESOURCE_CAPABILITIES[$type] ?? null;
            if ($share->active && $prefix !== null && is_string($id) && UuidV7::isValid($id)
                && $this->visible($db, $actor, $pin, $visibleMatrix, $prefix.'view', $type, $id)) {
                $remaining['share'] = true;
                break;
            }
        }
        $matrix = $this->roles->matrix($db, $role->id);
        $policy = $this->roles->fetchCurrentEntitlementPolicy($db, $auth->accountId, $auth->policyEpoch, true);
        $facts = [
            $binding, $company, $auth->actorId, $auth->principalId, $auth->principalType, $auth->sessionId, $auth->sessionEpoch,
            $auth->activeRoleId, $auth->roleRevision, $auth->assignmentId, $auth->accessEpoch, $auth->orgScopeEpoch, $auth->hierarchyEpoch,
            $auth->policyEpoch, hash('sha256', $policy->payload_jcs), $change, $subject, $role->id, $role->role_revision,
            $department, $isDefault, $matrix, $assignments, $epochs, $vector, $members, $groups, $shares, $acls,
        ];
        $canonical = (new JcsCanonicalizer())->canonicalize(json_encode($facts, JSON_THROW_ON_ERROR), zeroFloat: true);
        $digest = hash_hmac('sha256', "access.assignment.v1\0".$canonical, $this->encryption->getKey());

        return ['ifMatch' => '"assignment-'.$digest.'"', 'change' => $change, 'assignmentId' => $current?->id,
            'remaining' => array_keys($remaining)];
    }

    public function invalidate(object $db, PreparedAuthorization $auth, string $user): void
    {
        $epochs = new PgEpochFenceRepository($db);
        $epochs->bumpRoleEpoch($auth->accountId, $user);
        $epochs->bumpRevEpoch($auth->accountId, $user);
    }
}
