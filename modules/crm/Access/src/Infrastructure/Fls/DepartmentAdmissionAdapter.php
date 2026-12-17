<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Access\Infrastructure\Fls;

use FlexChassis\Kernel\Database\ScopedDatabasePort;
use FlexChassis\Kernel\Identifiers\UuidV7;
use FlexChassis\Kernel\Scope\ScopeContext;
use FlexChassis\Kernel\Scope\ScopeMode;
use FlexChassis\Wire\WireError;
use FlexCrm\Modules\Access\Application\Ports\EpochFenceRevalidator;
use FlexCrm\Modules\Access\Application\Queries\DepartmentImpactQuery;
use FlexCrm\Modules\Access\Contracts\AccessPipeline;
use FlexCrm\Modules\Access\Contracts\FieldPolicyEnforcer;
use FlexCrm\Modules\Access\Contracts\PreparedAuthorization;
use FlexCrm\Modules\Access\Infrastructure\AzGuard\AdmittedClaimsExtractor;
use FlexCrm\Modules\Access\Infrastructure\AzGuard\FlexCrmAccessContext;
use FlexCrm\Modules\Access\Infrastructure\AzGuard\OrgScopeResourceMatcher;
use FlexCrm\Modules\Access\Infrastructure\Repositories\PgDepartmentScopePlanRepository;
use FlexCrm\Modules\Organization\Contracts\AccessProof;
use FlexCrm\Modules\Organization\Contracts\DepartmentAdmission;
use FlexCrm\Modules\Organization\Contracts\PreparedDepartmentAdmission;
use Illuminate\Database\Query\Builder;
use PDO;

final readonly class DepartmentAdmissionAdapter implements DepartmentAdmission
{
    public function __construct(
        private AccessPipeline $pipeline,
        private AdmittedClaimsExtractor $claims,
        private EpochFenceRevalidator $fence,
        private ScopedDatabasePort $database,
        private FieldPolicyEnforcer $fields,
        private DepartmentImpactQuery $impact,
    ) {}

    public function prepare(
        AccessProof $operator,
        string $permission,
        array $fields,
        ?array $resource = null,
        ?array $input = null,
        array $query = [],
    ): PreparedDepartmentAdmission {
        $create = $permission === 'org.department.create';
        $mutation = match ($permission) {
            'org.department.view', 'org.member.view' => false,
            'org.department.create', 'org.department.edit', 'org.department.delete' => true,
            default => throw FlexCrmAccessContext::inactive(),
        };
        $claims = $this->claims->extract(FlexCrmAccessContext::class.'.delegation');
        if ($claims['proof'] !== $operator || $claims['company_mode'] !== 'scoped' || $claims['agent_id'] !== null
            || ($resource !== null && ($resource['company_id'] ?? null) !== $operator->companyId())
            || $mutation !== ($input !== null) || ($mutation && $resource === null) || $this->database->isActive()) {
            throw FlexCrmAccessContext::inactive();
        }
        $parent = $input['parent_id'] ?? null;
        if ($create) {
            $valid = $parent === null ? $resource === ['company_id' => $operator->companyId()]
                : is_string($parent) && ($resource['department_id'] ?? null) === $parent
                    && array_key_exists('owner_id', $resource)
                    && in_array($parent, $resource['department_ancestors'] ?? [], true);
            if (!$valid) {
                throw FlexCrmAccessContext::inactive();
            }
        }
        $grant = $this->pipeline->prepare($permission, $fields, feature: 'plan:base', input: $input, query: $query,
            resource: $resource, collection: $resource === null);
        if ($grant->staleEntitlements || $grant->policyEpoch !== $operator->policyEpoch()
            || $grant->mutation !== $mutation || $grant->permission !== $permission) {
            throw FlexCrmAccessContext::inactive();
        }
        if ($create && $parent === null && (
            $grant->dataScope !== 'company' || !in_array($operator->companyId(), $grant->companyScopeIds, true)
            || $grant->condition !== [] || $grant->stageScope !== []
        )) {
            throw new WireError('authorization_denied', 403, 'The requested operation is unavailable.');
        }
        $this->impact->prepare($operator);

        return new class($operator, $grant, $resource, $this->fence, $this->database, $this->fields, $this->impact) implements PreparedDepartmentAdmission {
            private ?ScopeContext $scope = null;
            private ?PDO $pdo = null;

            public function __construct(
                private readonly AccessProof $operator,
                private readonly PreparedAuthorization $grant,
                private readonly ?array $resource,
                private readonly EpochFenceRevalidator $fence,
                private readonly ScopedDatabasePort $database,
                private readonly FieldPolicyEnforcer $fields,
                private readonly DepartmentImpactQuery $impact,
            ) {}

            public function revalidate(): void
            {
                $this->scope = null;
                $this->pdo = null;
                $db = $this->database->connection();
                $grant = $this->grant;
                $proof = $this->operator;
                $scope = $this->database->scope();
                if ($scope->binding === null || $scope->scopeMode !== ScopeMode::Scoped || $grant->connection !== $db
                    || $grant->accountId !== $proof->accountId() || $grant->companyId !== $proof->companyId()
                    || $grant->actorId !== $proof->actorId() || $grant->activeRoleId !== $proof->roleId()
                    || $grant->principalId !== $proof->principalId() || $grant->roleRevision !== $proof->roleRevision()
                    || $grant->sessionEpoch !== $proof->sessionEpoch() || $grant->policyEpoch !== $proof->policyEpoch()
                    || $grant->accessEpoch !== $proof->accessEpoch() || $grant->hierarchyEpoch !== $proof->orgEpoch()) {
                    throw FlexCrmAccessContext::inactive();
                }
                $this->fence->revalidate($grant, $db, wire: true);
                $this->impact->assertCurrentPolicy($proof);
                $this->scope = $scope;
                $this->pdo = $db->getRawPdo();
            }

            public function restrict(Builder $query, string $alias): void
            {
                $this->assertBound();
                $g = $this->grant;
                $user = $alias === 'u';
                if ($this->resource !== null || $query->getConnection() !== $g->connection
                    || $g->permission !== match ($alias) {
                        'd' => 'org.department.view',
                        'u' => 'org.member.view',
                        default => throw FlexCrmAccessContext::inactive(),
                    }
                    || $g->stageScope !== [] || array_diff_key($g->condition, array_flip(['dept_membership_filter', 'tree_from_all_memberships'])) !== []) {
                    throw FlexCrmAccessContext::inactive();
                }
                $this->applyCompanyAndAcl($query, $alias);
                if (in_array($g->dataScope, ['company', 'holding_all', 'holding_subtree'], true)
                    && in_array($g->companyId, $g->companyScopeIds, true)) {
                    return;
                }
                if (in_array($g->dataScope, ['own', 'coassignee'], true)) {
                    $query->where($user ? 'u.id' : 'd.head_user_id', $g->actorId);

                    return;
                }
                $plan = $g->departmentPlan;
                if (!in_array($g->dataScope, ['department', 'department_tree'], true) || empty($plan['ids'])) {
                    $query->whereRaw('FALSE');

                    return;
                }
                $query->whereExists(static function (Builder $q) use ($g, $plan, $user): void {
                    $q->from('org.org_departments as admitted')->where('admitted.company_id', $g->companyId)->whereNull('admitted.deleted_at');
                    if ($user) {
                        $q->join('org.org_department_members as dm_scope', 'dm_scope.department_id', '=', 'admitted.id')
                            ->whereColumn('dm_scope.user_id', 'u.id')->whereColumn('dm_scope.company_id', 'admitted.company_id');
                    } else {
                        $q->whereColumn('admitted.id', 'd.id');
                    }
                    if ($plan['tree'] && count($plan['ids']) > PgDepartmentScopePlanRepository::ARRAY_LIMIT) {
                        $q->join('org.org_dept_closure as scope_tree', 'scope_tree.descendant_id', '=', 'admitted.id')
                            ->whereColumn('scope_tree.company_id', 'admitted.company_id')->whereIn('scope_tree.ancestor_id', $plan['roots']);
                    } else {
                        $q->whereIn('admitted.id', $plan['ids']);
                    }
                });
            }

            /** Apply identical ACL semantics to the collection and the exact row check. */
            private function applyCompanyAndAcl(Builder $query, string $alias): void
            {
                $g = $this->grant;
                [$type, $column] = match ($alias) {
                    'd' => ['org_department', 'd.id'],
                    'u' => ['org_user', 'u.id'],
                    'c' => ['org_company', 'c.id'],
                    default => throw FlexCrmAccessContext::inactive(),
                };
                $query->useWritePdo();
                if ($alias === 'u') {
                    $query->whereNull('u.deleted_at')->whereExists(static fn (Builder $q) => $q
                        ->from('org.org_company_members as company_member')->whereColumn('company_member.user_id', 'u.id')
                        ->where('company_member.company_id', $g->companyId)->whereNull('company_member.deleted_at'));
                } elseif ($alias === 'c') {
                    $query->where('c.id', $g->companyId)->whereNull('c.deleted_at');
                } else {
                    $query->where('d.company_id', $g->companyId);
                    if ($g->permission === 'org.department.create') {
                        $query->whereNull('d.deleted_at');
                    }
                }

                // Even an expired-only ACL closes the default-open case.
                $entries = $query->getConnection()->table('access.acc_resource_acls as acl')
                    ->selectRaw('1')->where('acl.company_id', $g->companyId)->where('acl.resource_type', $type)
                    ->whereColumn('acl.resource_id', $column);
                $department = $query->getConnection()->table('org.org_department_members as member')
                    ->selectRaw('1')->join('org.org_departments as live', 'live.id', '=', 'member.department_id')
                    ->whereColumn('member.company_id', 'acl.company_id')
                    ->whereColumn('live.company_id', 'member.company_id')->whereNull('live.deleted_at')
                    ->whereColumn('member.department_id', 'acl.subject_id')->where('member.user_id', $g->actorId);
                $group = $query->getConnection()->table('access.acc_node_ancestors as membership')
                    ->selectRaw('1')->whereColumn('membership.company_id', 'acl.company_id')
                    ->where('membership.resource_type', 'group_membership')->where('membership.depth', 1)
                    ->whereColumn('membership.ancestor_id', 'acl.subject_id')->where('membership.descendant_id', $g->actorId);
                $matching = (clone $entries)
                    ->whereRaw('(acl.expires_at IS NULL OR acl.expires_at > pg_catalog.statement_timestamp())')
                    ->whereIn('acl.access_level', $g->mutation ? ['write', 'owner'] : ['read', 'write', 'owner'])
                    ->where(static fn (Builder $subject) => $subject
                        ->where(static fn (Builder $q) => $q->where('acl.subject_type', 'user')->where('acl.subject_id', $g->actorId))
                        ->orWhere(static fn (Builder $q) => $q->where('acl.subject_type', 'role')->where('acl.subject_id', $g->activeRoleId))
                        ->orWhere(static fn (Builder $q) => $q->where('acl.subject_type', 'department')->whereExists($department))
                        ->orWhere(static fn (Builder $q) => $q->where('acl.subject_type', 'group')->whereExists($group)));
                $query->where(static fn (Builder $q) => $q->whereNotExists($entries)->orWhereExists($matching));
            }

            public function assertRow(array $facts): void
            {
                $this->assertBound();
                $g = $this->grant;
                [$table, $alias, $id] = match (true) {
                    $g->permission === 'org.member.view' => ['org.org_users as u', 'u', $facts['owner_id'] ?? null],
                    $g->permission === 'org.department.create' && $facts === ['company_id' => $g->companyId]
                        => ['org.org_companies as c', 'c', $g->companyId],
                    default => ['org.org_departments as d', 'd', $facts['department_id'] ?? null],
                };
                $snapshot = ['departments' => [$g->permission => $g->departmentPlan],
                    'visible_companies' => $g->companyScopeIds, 'subtree_companies' => $g->companyScopeIds];
                $grant = ['data_scope' => $g->dataScope, 'condition' => $g->condition, 'stage_scope' => $g->stageScope];
                if (!is_string($id) || !UuidV7::isValid($id) || ($facts['company_id'] ?? null) !== $g->companyId
                    || array_key_exists('collection', $facts)
                    || ($this->resource !== null && $this->resource !== $facts)
                    || !OrgScopeResourceMatcher::allows(['actor_id' => $g->actorId, 'company_id' => $g->companyId],
                        $snapshot, $grant, $g->permission, (object) $facts)) {
                    throw new WireError('authorization_denied', 403, 'The requested operation is unavailable.');
                }
                $row = $this->database->connection()->table($table)->where($alias.'.id', $id);
                $this->applyCompanyAndAcl($row, $alias);
                if (!$row->exists()) {
                    throw new WireError('authorization_denied', 403, 'The requested operation is unavailable.');
                }
            }

            public function project(array $record): array
            {
                $this->assertBound();

                return $this->fields->projectRead($this->grant->fields, $record);
            }

            private function assertBound(): void
            {
                if ($this->scope === null || !$this->database->isActive() || $this->database->scope() !== $this->scope
                    || $this->pdo !== $this->database->connection()->getRawPdo() || !$this->pdo?->inTransaction()) {
                    throw FlexCrmAccessContext::inactive();
                }
            }
        };
    }
}
