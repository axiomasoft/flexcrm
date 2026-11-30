<?php

declare(strict_types=1);

namespace FlexCrm\Modules\AccessControl\Infrastructure\AzGuard;

use AzGuard\Contracts\Authorization\EvaluationContext;
use AzGuard\Contracts\Authorization\FiltersAccessQueries;
use AzGuard\Kernel\Decision\AccessPredicate;
use AzGuard\Kernel\Decision\AccessRequest;
use AzGuard\Kernel\Decision\Grant;
use AzGuard\Kernel\Decision\RoleContribution;
use FlexChassis\Runtime\Tenancy\TenantRefBridge;
use Illuminate\Database\ConnectionInterface;

final readonly class PreResolvedOrgScopeCompiler implements FiltersAccessQueries
{
    private const int ARRAY_LIMIT = 500;

    public function __construct(private FlexCrmAccessContext $context) {}

    public static function resolve(ConnectionInterface $db, array $claims, ?string $pin, array $permissions): array
    {
        $plans = [];
        foreach ($permissions as $permission => $grant) {
            $scope = $grant['data_scope'];
            $condition = $grant['condition'];
            if ($grant['effect'] !== 'allow' || !in_array($scope, ['department', 'department_tree'], true)
                || !self::supportsConditions($condition)) {
                continue;
            }
            $tree = $scope === 'department_tree';
            $filter = $condition['dept_membership_filter'] ?? ($tree || $claims['active_role_slug'] === 'department_head' ? 'lead_only' : 'any_membership');
            if ($tree && ($condition['tree_from_all_memberships'] ?? false) === true) {
                $filter = 'any_membership';
            }
            $key = $scope.':'.$filter;
            if (!isset($plans[$key])) {
                $plans[$key] = self::departmentPlan($db, $claims, $pin, $filter, $tree);
            }
            $plans[$permission] = $plans[$key];
        }

        return array_intersect_key($plans, $permissions);
    }

    private static function departmentPlan(ConnectionInterface $db, array $claims, ?string $pin, string $filter, bool $tree): array
    {
        $company = $claims['company_id'];
        $roots = [$pin];
        if ($pin === null) {
            $query = $db->table('org.org_department_members as m')->useWritePdo()
                ->join('org.org_departments as d', static fn ($join) => $join->on('d.id', 'm.department_id')->on('d.company_id', 'm.company_id'))
                ->where('m.company_id', $company)->where('m.user_id', $claims['actor_id'])->whereNull('d.deleted_at');
            match ($filter) {
                'lead_only' => $query->whereIn('m.role', ['head', 'deputy']),
                'primary_only' => $query->where('m.is_primary', true),
                'any_membership' => $query,
                default => throw FlexCrmAccessContext::inactive(),
            };
            $roots = $query->orderBy('m.department_id')->pluck('m.department_id')->all();
        } elseif (!$db->table('org.org_departments')->useWritePdo()->where('id', $pin)->where('company_id', $company)
            ->whereNull('deleted_at')->exists()) {
            $roots = [];
        }
        $ids = $roots;
        if ($tree && $roots !== []) {
            $ids = $db->table('org.org_dept_closure')->useWritePdo()->where('company_id', $company)
                ->whereRaw('ancestor_id = ANY(?::uuid[])', ['{'.implode(',', $roots).'}'])->distinct()
                ->orderBy('descendant_id')->limit(self::ARRAY_LIMIT + 1)->pluck('descendant_id')->all();
        }

        return ['ids' => $ids, 'roots' => $roots, 'tree' => $tree, 'membership_filter' => $pin === null ? $filter : null];
    }

    public static function departments(array $ids, array $roots, bool $tree = true): AccessPredicate
    {
        $ids = array_values(array_unique($ids));

        return match (true) {
            $ids === [] => AccessPredicate::deny(),
            count($ids) === 1 => AccessPredicate::eq('department_id', $ids[0]),
            count($ids) <= self::ARRAY_LIMIT => AccessPredicate::in('department_id', $ids),
            $roots === [] => AccessPredicate::deny(),
            default => AccessPredicate::exists('departmentClosure', AccessPredicate::all(
                AccessPredicate::in('ancestor_id', $roots),
                $tree ? AccessPredicate::pass() : AccessPredicate::eq('depth', 0),
            )),
        };
    }

    public function predicate(
        AccessRequest $request,
        string $resourceType,
        EvaluationContext $context,
        Grant|RoleContribution|null $contribution = null,
    ): AccessPredicate {
        $claim = $this->context->claims();
        $permission = $request->permission()->local();
        $grant = $this->context->snapshot()['permissions'][$permission] ?? [];
        $condition = $grant['condition'] ?? [];
        if (!self::supportsConditions($condition)) {
            return AccessPredicate::deny();
        }
        $plan = $this->context->snapshot()['departments'][$permission] ?? ['ids' => [], 'roots' => [], 'tree' => false];
        $company = AccessPredicate::eq('company_id', $claim['company_id']);
        $actor = $claim['actor_id'];
        $own = AccessPredicate::eq(self::ownerField($condition), $actor);
        $coassigned = AccessPredicate::exists('coassignees', AccessPredicate::eq('user_id', $actor));
        $scope = match ($grant['data_scope'] ?? 'none') {
            'own' => AccessPredicate::all($company, $own),
            'coassignee' => AccessPredicate::all($company, AccessPredicate::any($own, $coassigned)),
            'department', 'department_tree' => AccessPredicate::all($company, self::departments($plan['ids'], $plan['roots'], $plan['tree'])),
            'company' => $company,
            'holding_subtree' => $this->companyPredicate($this->context->snapshot()['subtree_companies']),
            'holding_all' => $this->companyPredicate($this->context->snapshot()['visible_companies']),
            default => AccessPredicate::deny(),
        };
        if (($condition['include_member_of_group'] ?? false) === true) {
            $scope = AccessPredicate::any($scope, AccessPredicate::all($company,
                AccessPredicate::exists('groupMembers', AccessPredicate::eq('user_id', $actor)),
            ));
        }
        $author = AccessPredicate::eq('author_id', $actor);
        if (($condition['task_accept_author_or_perm'] ?? false) === true) {
            $scope = AccessPredicate::any($scope, AccessPredicate::all($company, $author));
        }
        if (($condition['task_accept_author_only'] ?? false) === true) {
            $scope = AccessPredicate::all($scope, $author);
        }
        if (($condition['task_assignee_only'] ?? false) === true) {
            $scope = AccessPredicate::all($scope, AccessPredicate::eq('assignee_id', $actor));
        }
        if (($condition['publisher_not_editor'] ?? false) === true) {
            $scope = AccessPredicate::all($scope, AccessPredicate::notNull('last_editor_identity_id'),
                AccessPredicate::not(AccessPredicate::eq('last_editor_identity_id', $actor)));
        }
        if (($condition['requires_ack'] ?? false) === true) {
            $scope = AccessPredicate::all($scope, AccessPredicate::exists('acknowledgements', AccessPredicate::eq('user_id', $actor)));
        }

        return AccessPredicate::all($scope, $this->stagePredicate($grant['stage_scope'] ?? [], $permission));
    }

    public function allows(array $grant, string $permission, ?object $resource): bool
    {
        $scope = $grant['data_scope'] ?? 'none';
        $condition = $grant['condition'] ?? [];
        if (!self::supportsConditions($condition)) {
            return false;
        }
        if ($resource instanceof \stdClass && ($resource->collection ?? false) === true) {
            return $scope !== 'none' || ($condition['include_member_of_group'] ?? false) === true;
        }
        if ($resource === null) {
            return in_array($scope, ['company', 'holding_subtree', 'holding_all'], true)
                && ($grant['stage_scope'] ?? []) === [] && $condition === [];
        }
        $claim = $this->context->claims();
        $actor = $claim['actor_id'];
        $ownerField = self::ownerField($condition);
        $sameCompany = ($resource->company_id ?? null) === $claim['company_id'];
        $plan = $this->context->snapshot()['departments'][$permission] ?? ['ids' => [], 'roots' => [], 'tree' => false];
        $scoped = match ($scope) {
            'own' => ($resource->{$ownerField} ?? null) === $actor,
            'coassignee' => ($resource->{$ownerField} ?? null) === $actor || in_array($actor, $resource->coassignee_ids ?? [], true),
            'department', 'department_tree' => self::matchesDepartment($plan, $resource->department_id ?? null, $resource->department_ancestors ?? []),
            'company', 'holding_subtree', 'holding_all' => true,
            default => false,
        };
        $companies = match ($scope) {
            'holding_subtree' => $this->context->snapshot()['subtree_companies'],
            'holding_all' => $this->context->snapshot()['visible_companies'],
            default => [$claim['company_id']],
        };
        $author = ($resource->author_id ?? null) === $actor;
        $editor = $resource->last_editor_identity_id ?? null;
        $allowed = in_array($resource->company_id ?? null, $companies, true) && $scoped;
        $allowed = $allowed || ($sameCompany && (
            (($condition['include_member_of_group'] ?? false) === true && in_array($actor, $resource->group_member_ids ?? [], true))
            || (($condition['task_accept_author_or_perm'] ?? false) === true && $author)
        ));

        return $allowed
            && (($condition['task_accept_author_only'] ?? false) !== true || $author)
            && (($condition['task_assignee_only'] ?? false) !== true || ($resource->assignee_id ?? null) === $actor)
            && (($condition['publisher_not_editor'] ?? false) !== true
                || (is_string($editor) && TenantRefBridge::isUuidV7($editor) && $editor !== $actor))
            && (($condition['requires_ack'] ?? false) !== true || in_array($actor, $resource->acknowledged_by ?? [], true))
            && $this->allowsStage($grant['stage_scope'] ?? [], $permission, $resource);
    }

    private static function supportsConditions(array $conditions): bool
    {
        foreach ($conditions as $key => $value) {
            $valid = match ($key) {
                'dept_membership_filter' => in_array($value, ['lead_only', 'primary_only', 'any_membership'], true),
                'tree_from_all_memberships', 'include_member_of_group', 'task_accept_author_or_perm',
                'task_accept_author_only', 'task_assignee_only', 'publisher_not_editor', 'requires_ack' => is_bool($value),
                default => false,
            };
            if (!$valid) {
                return false;
            }
        }

        return true;
    }

    private static function ownerField(array $condition): string
    {
        return match (true) {
            ($condition['task_assignee_only'] ?? false) === true => 'assignee_id',
            ($condition['task_accept_author_only'] ?? false) === true => 'author_id',
            default => 'owner_id',
        };
    }

    private function companyPredicate(array $ids): AccessPredicate
    {
        return match (count($ids)) {
            0 => AccessPredicate::deny(),
            1 => AccessPredicate::eq('company_id', $ids[0]),
            default => AccessPredicate::in('company_id', $ids),
        };
    }

    public static function matchesDepartment(array $plan, ?string $department, array $ancestors): bool
    {
        if ($department === null) {
            return false;
        }
        if (count($plan['ids']) <= self::ARRAY_LIMIT || !$plan['tree']) {
            return in_array($department, $plan['ids'], true);
        }

        return array_intersect($plan['roots'], $ancestors) !== [];
    }

    private function allowsStage(array $stages, string $permission, object $resource): bool
    {
        if ($stages === []) {
            return true;
        }
        $rule = $stages['pipelines'][$resource->pipeline_id ?? ''] ?? $stages['default'] ?? [];
        $stage = $resource->stage ?? '';

        return in_array($stage, $rule['visible_stages'] ?? [], true)
            && (!str_ends_with($permission, '.move_stage') || in_array($resource->target_stage ?? '', $rule['move_transitions'][$stage] ?? [], true));
    }

    private function stagePredicate(array $stages, string $permission): AccessPredicate
    {
        if ($stages === []) {
            return AccessPredicate::pass();
        }
        if (str_ends_with($permission, '.move_stage')) {
            return AccessPredicate::deny();
        }
        $predicates = [];
        $pipelines = $stages['pipelines'] ?? [];
        foreach ($pipelines as $id => $rule) {
            if (($rule['visible_stages'] ?? []) !== []) {
                $predicates[] = AccessPredicate::all(AccessPredicate::eq('pipeline_id', $id), AccessPredicate::in('stage', $rule['visible_stages']));
            }
        }
        if (($stages['default']['visible_stages'] ?? []) !== []) {
            $defaults = AccessPredicate::in('stage', $stages['default']['visible_stages']);
            $predicates[] = $pipelines === [] ? $defaults : AccessPredicate::all(
                AccessPredicate::not(AccessPredicate::in('pipeline_id', array_keys($pipelines))), $defaults,
            );
        }

        return $predicates === [] ? AccessPredicate::deny() : AccessPredicate::any(...$predicates);
    }
}
