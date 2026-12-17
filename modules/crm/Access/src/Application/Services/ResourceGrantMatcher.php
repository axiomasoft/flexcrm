<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Access\Application\Services;

use FlexChassis\Kernel\Scope\ScopeMode;
use FlexCrm\Modules\Access\Application\AccessExplainService;
use FlexCrm\Modules\Access\Application\Data\AccessEvaluationContext;
use FlexCrm\Modules\Access\Contracts\FieldPolicyMode;
use FlexCrm\Modules\Access\Contracts\ResolvedFieldPolicy;
use FlexCrm\Modules\Access\Domain\DataScope;
use stdClass;

final class ResourceGrantMatcher
{
    private const int DEPARTMENT_ARRAY_LIMIT = 500;

    public const array RESOURCE_CAPABILITIES = [
        'org_company' => 'org.company.',
        'org_department' => 'org.department.',
        'org_user' => 'org.member.',
        'crm_deal' => 'crm.deal.',
        'tsk_task' => 'tsk.task.',
    ];

    public static function denyReason(stdClass $features, bool $active, array $check, ?array $grant): ?string
    {
        $feature = AccessExplainService::featureFor($check['capability']);
        if ($feature !== null && ($features->{$feature} ?? false) !== true) {
            return 'tariff_feature_disabled';
        }
        if (!$active) {
            return 'active_role_mismatch';
        }
        if ($grant === null || ($grant['effect'] ?? null) !== 'allow' || !self::supportedScope($grant)) {
            return 'rbac_denied';
        }
        $field = $check['field'] ?? null;
        if ($field !== null) {
            $policy = ResolvedFieldPolicy::resolve(AccessExplainService::paths($field), $grant['field_policy']);
            $minimum = self::isReadAction($grant['action'] ?? substr((string) strrchr($check['capability'], '.'), 1))
                ? FieldPolicyMode::Masked
                : FieldPolicyMode::ReadWrite;
            if ($policy->mode($field)->rank() < $minimum->rank()) {
                return 'fls_denied';
            }
        }

        return null;
    }

    /** @return list<string> */
    public static function collectGroupIds(array $acl, array $resources): array
    {
        $ids = [];
        foreach ($acl as $entries) {
            foreach ($entries as $entry) {
                if ($entry->subject_type === 'group') {
                    $ids[$entry->subject_id] = true;
                }
            }
        }
        foreach ($resources as $rows) {
            foreach ($rows as $row) {
                if (isset($row->group_id) && $row->group_id !== '') {
                    $ids[$row->group_id] = true;
                }
            }
        }

        return array_keys($ids);
    }

    public static function applyResourceDecisions(
        AccessEvaluationContext $context,
        ScopeMode $scopeMode,
        array $visibleScopeIds,
        string $type,
        array $items,
        array $resources,
        array $acl,
        array $actorDepartments,
        array $groups,
        array $departments,
        array $subtree,
        array $resourceDepartments,
        array $ancestors,
        array &$results,
    ): void {
        $prefix = self::RESOURCE_CAPABILITIES[$type] ?? null;
        foreach ($items as $ref => $check) {
            $id = $check['resource_id'];
            $grant = $check['grant'];
            $capability = $check['capability'];
            $rows = $resources[$id] ?? [];
            $reason = $rows === [] ? 'rls_denied' : 'rbac_denied';
            if ($prefix !== null && str_starts_with($capability, $prefix)) {
                foreach ($rows as $resource) {
                    $company = $resource->company_id;
                    $subjectDepartments = $actorDepartments[$company] ?? [];
                    $subjectGroups = $groups[$company] ?? [];
                    $entries = $acl[$company.':'.$id] ?? [];
                    $plan = $departments[$capability] ?? null;
                    $matches = false;
                    foreach ($resourceDepartments[$company.':'.$id] ?? [] as $department) {
                        if ($plan !== null && self::matchesDepartmentPlan($plan, $department, $ancestors[$department] ?? [])) {
                            $matches = true;
                            break;
                        }
                    }
                    if (!self::withinGrant($context, $resource, $grant, $matches, $subtree, $visibleScopeIds, $subjectGroups)) {
                        continue;
                    }
                    $reason = 'acl_denied';
                    if (self::allowsAcl($entries, $context, $subjectDepartments, $subjectGroups, self::isReadAction($grant['action']))) {
                        $reason = null;
                        break;
                    }
                }
            }
            $results[$ref]['allowed'] = $reason === null;
            $results[$ref]['deny_reason'] = $reason;
            $results[$ref]['effective_scope'] = $reason === null ? self::effectiveScope($grant['data_scope'], $scopeMode) : 'none';
        }
    }

    private static function supportedScope(array $grant): bool
    {
        $scope = is_string($grant['data_scope'] ?? null) ? DataScope::tryFrom($grant['data_scope']) : null;

        return $scope !== null && $scope !== DataScope::AssignedObject
            && ($scope !== DataScope::None || ($grant['condition']['include_member_of_group'] ?? false) === true);
    }

    public static function withinGrant(
        AccessEvaluationContext $claims,
        object $resource,
        array $grant,
        bool $inDepartment,
        array $subtree,
        array $visible,
        array $groups,
    ): bool {
        if (!self::supportedScope($grant) || ($grant['effect'] ?? 'allow') !== 'allow'
            || !is_array($grant['condition'] ?? null) || !is_array($grant['stage_scope'] ?? null)
            || ($grant['data_scope'] === 'holding_subtree' && $subtree === [])
            || ($grant['data_scope'] === 'holding_all' && $visible === [])) {
            return false;
        }
        $condition = $grant['condition'];
        if (array_diff_key($condition, array_flip([
            'dept_membership_filter', 'tree_from_all_memberships',
            'task_assignee_only', 'task_accept_author_only', 'task_accept_author_or_perm', 'include_member_of_group',
        ])) !== []) {
            return false;
        }
        $stages = $grant['stage_scope'];
        if ($stages !== []) {
            $stageRule = $stages['pipelines'][$resource->pipeline_id ?? ''] ?? $stages['default'] ?? [];
            if ($grant['action'] === 'move_stage' || !in_array($resource->stage ?? null, $stageRule['visible_stages'] ?? [], true)) {
                return false;
            }
        }
        $company = $resource->company_id;
        $sameCompany = $company === $claims->companyId;
        $own = ($resource->owner_id ?? null) === $claims->actorId;
        $author = ($resource->author_id ?? null) === $claims->actorId;
        $task = $grant['module_key'] === 'tsk' && $grant['entity_key'] === 'task';
        if (($condition['task_assignee_only'] ?? false) === true && !($task && $own)
            || ($condition['task_accept_author_only'] ?? false) === true && !($task && $author)
            || ($task && in_array($grant['action'], ['submit', 'complete'], true) && !$own)) {
            return false;
        }
        if ($sameCompany && (($grant['data_scope'] !== 'none' && ($condition['task_accept_author_or_perm'] ?? false) === true && $task && $author)
            || ($condition['include_member_of_group'] ?? false) === true && in_array($resource->group_id ?? null, $groups, true))) {
            return true;
        }

        return match ($grant['data_scope']) {
            'own' => $sameCompany && (($condition['task_accept_author_only'] ?? false) === true ? $author : $own),
            'coassignee' => $sameCompany && ($own || ($resource->coassigned ?? false) === true),
            'department', 'department_tree' => $sameCompany && $inDepartment,
            'company' => $sameCompany,
            'holding_subtree' => in_array($company, $subtree, true),
            'holding_all' => in_array($company, $visible, true),
            default => false,
        };
    }

    public static function allowsAcl(
        iterable $entries,
        AccessEvaluationContext $claims,
        array $departments,
        array $groups,
        bool $read,
    ): bool {
        $hasAcl = false;
        foreach ($entries as $entry) {
            $hasAcl = true;
            if (!$entry->active) {
                continue;
            }
            $subject = match ($entry->subject_type) {
                'user' => $entry->subject_id === $claims->actorId,
                'role' => $entry->subject_id === $claims->activeRoleId,
                'department' => in_array($entry->subject_id, $departments, true),
                'group' => in_array($entry->subject_id, $groups, true),
                default => false,
            };
            if ($subject && (in_array($entry->access_level, ['write', 'owner'], true) || ($read && $entry->access_level === 'read'))) {
                return true;
            }
        }

        return !$hasAcl;
    }

    public static function matchesDepartmentPlan(array $plan, ?string $department, array $ancestors): bool
    {
        if ($department === null) {
            return false;
        }
        if (count($plan['ids']) <= self::DEPARTMENT_ARRAY_LIMIT || !$plan['tree']) {
            return in_array($department, $plan['ids'], true);
        }

        return array_intersect($plan['roots'], $ancestors) !== [];
    }

    public static function effectiveScope(string $grant, ScopeMode $mode): string
    {
        if (!in_array($grant, ['holding_subtree', 'holding_all'], true)) {
            return $grant;
        }

        return match ($mode) {
            ScopeMode::Scoped => 'company',
            ScopeMode::HoldingSubtree => 'holding_subtree',
            ScopeMode::HoldingAll => $grant,
            ScopeMode::System => 'none',
        };
    }

    public static function isReadAction(string $action): bool
    {
        return in_array(explode('_', $action, 2)[0], ['read', 'view', 'get', 'list', 'search', 'export', 'download'], true);
    }
}
