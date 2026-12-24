<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Access\Infrastructure\AzGuard;

use AzGuard\Contracts\Authorization\EvaluationContext;
use AzGuard\Contracts\Authorization\FiltersAccessQueries;
use AzGuard\Kernel\Decision\AccessPredicate;
use AzGuard\Kernel\Decision\AccessRequest;
use AzGuard\Kernel\Decision\Grant;
use AzGuard\Kernel\Decision\RoleContribution;
use FlexCrm\Modules\Access\Infrastructure\Repositories\PgDepartmentScopePlanRepository;
use FlexCrm\Modules\Access\Contracts\ScopeRules;
use Illuminate\Database\ConnectionInterface;

final readonly class PreResolvedOrgScopeCompiler implements FiltersAccessQueries
{
    public function __construct(private FlexCrmAccessContext $context) {}

    public static function resolve(ConnectionInterface $db, array $claims, ?string $pin, array $permissions): array
    {
        return self::compile($claims, $permissions, static fn (string $filter, bool $tree): array =>
            PgDepartmentScopePlanRepository::fetchPlan($db, $claims['company_id'], $claims['actor_id'], $pin, $filter, $tree));
    }

    /**
     * Resolve one role against an explicit Organization state. The same permission
     * defaults and filters apply when reading a live role or simulating a change.
     *
     * @param array<string, string> $paths Department ID to active path in the current company
     * @param list<array{department_id: string, role: string, is_primary: bool}> $memberships
     */
    public static function forMemberships(
        array $claims, ?string $pin, array $permissions, array $memberships, array $paths,
    ): array {
        return self::compile($claims, $permissions, static fn (string $filter, bool $tree): array =>
            PgDepartmentScopePlanRepository::planForMemberships($memberships, $paths, $pin, $filter, $tree));
    }

    private static function compile(array $claims, array $permissions, callable $resolve): array
    {
        $compiled = [];
        $plans = [];
        foreach ($permissions as $permission => $grant) {
            $scope = $grant['data_scope'];
            $condition = $grant['condition'];
            if ($grant['effect'] !== 'allow' || !in_array($scope, ['department', 'department_tree'], true)
                || !ScopeRules::supportsConditions($condition)) {
                continue;
            }
            $tree = $scope === 'department_tree';
            $filter = $condition['dept_membership_filter']
                ?? ($tree || $claims['active_role_slug'] === 'department_head' ? 'lead_only' : 'any_membership');
            if ($tree && ($condition['tree_from_all_memberships'] ?? false) === true) {
                $filter = 'any_membership';
            }
            $key = $scope.':'.$filter;
            $compiled[$permission] = $plans[$key] ??= $resolve($filter, $tree);
        }

        return $compiled;
    }

    public static function departments(array $ids, array $roots, bool $tree = true): AccessPredicate
    {
        $ids = array_values(array_unique($ids));

        return match (true) {
            $ids === [] => AccessPredicate::deny(),
            count($ids) === 1 => AccessPredicate::eq('department_id', $ids[0]),
            count($ids) <= PgDepartmentScopePlanRepository::ARRAY_LIMIT => AccessPredicate::in('department_id', $ids),
            $roots === [] => AccessPredicate::deny(),
            default => AccessPredicate::exists('departmentClosure', AccessPredicate::all(
                AccessPredicate::in('ancestor_id', $roots),
                $tree ? AccessPredicate::pass() : AccessPredicate::eq('depth', 0),
            )),
        };
    }

    public static function matchesDepartment(array $plan, ?string $department, array $ancestors): bool
    {
        return ScopeRules::matchesDepartmentPlan($plan, $department, $ancestors);
    }

    public function predicate(
        AccessRequest $request, string $resourceType, EvaluationContext $context, Grant|RoleContribution|null $contribution = null,
    ): AccessPredicate {
        $claim = $this->context->claims();
        $permission = $request->permission()->local();
        $snapshot = $this->context->snapshot();
        $grant = $snapshot['permissions'][$permission] ?? [];
        $condition = OrgScopeResourceMatcher::grantConditions($grant, $permission);
        if (($grant['effect'] ?? null) !== 'allow' || $condition === null
            || (($grant['data_scope'] ?? null) === 'holding_subtree' && empty($snapshot['subtree_companies']))
            || (($grant['data_scope'] ?? null) === 'holding_all' && empty($snapshot['visible_companies']))) {
            return AccessPredicate::deny();
        }
        $plan = $snapshot['departments'][$permission] ?? ['ids' => [], 'roots' => [], 'tree' => false];
        $company = AccessPredicate::eq('company_id', $claim['company_id']);
        $actor = $claim['actor_id'];
        $own = AccessPredicate::eq(OrgScopeResourceMatcher::ownerField($condition), $actor);
        $scope = match ($grant['data_scope'] ?? 'none') {
            'own' => AccessPredicate::all($company, $own),
            'coassignee' => AccessPredicate::all($company, AccessPredicate::any($own, AccessPredicate::exists('coassignees', AccessPredicate::eq('user_id', $actor)))),
            'department', 'department_tree' => AccessPredicate::all($company, self::departments($plan['ids'], $plan['roots'], $plan['tree'])),
            'company' => $company,
            'holding_subtree' => $this->companyPredicate($snapshot['subtree_companies']),
            'holding_all' => $this->companyPredicate($snapshot['visible_companies']),
            default => AccessPredicate::deny(),
        };
        return AccessPredicate::all(
            self::withConditions($scope, $company, $actor, $condition),
            self::stagePredicate($grant['stage_scope'] ?? [], $permission),
        );
    }

    public static function withConditions(AccessPredicate $scope, AccessPredicate $company, string $actor, array $condition): AccessPredicate
    {
        if (($condition['include_member_of_group'] ?? false) === true) {
            $scope = AccessPredicate::any($scope, AccessPredicate::all($company, AccessPredicate::exists('groupMembers', AccessPredicate::eq('user_id', $actor))));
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
            $scope = AccessPredicate::all($scope, AccessPredicate::notNull('last_editor_identity_id'), AccessPredicate::not(AccessPredicate::eq('last_editor_identity_id', $actor)));
        }
        if (($condition['requires_ack'] ?? false) === true) {
            $scope = AccessPredicate::all($scope, AccessPredicate::exists('acknowledgements', AccessPredicate::eq('user_id', $actor)));
        }

        return $scope;
    }

    public function allows(array $grant, string $permission, ?object $resource): bool
    {
        return OrgScopeResourceMatcher::allows($this->context->claims(), $this->context->snapshot(), $grant, $permission, $resource);
    }

    private function companyPredicate(array $ids): AccessPredicate
    {
        return match (count($ids)) {
            0 => AccessPredicate::deny(),
            1 => AccessPredicate::eq('company_id', $ids[0]),
            default => AccessPredicate::in('company_id', $ids),
        };
    }

    public static function stagePredicate(array $stages, string $permission): AccessPredicate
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
            $predicates[] = $pipelines === [] ? $defaults : AccessPredicate::all(AccessPredicate::notNull('pipeline_id'), AccessPredicate::not(AccessPredicate::in('pipeline_id', array_keys($pipelines))), $defaults);
        }

        return $predicates === [] ? AccessPredicate::deny() : AccessPredicate::any(...$predicates);
    }
}
