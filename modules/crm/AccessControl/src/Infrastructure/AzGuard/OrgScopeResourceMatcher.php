<?php

declare(strict_types=1);

namespace FlexCrm\Modules\AccessControl\Infrastructure\AzGuard;

use FlexChassis\Runtime\Tenancy\TenantRefBridge;
use FlexCrm\Modules\AccessControl\Infrastructure\Repositories\PgDepartmentScopePlanRepository;
use stdClass;

final class OrgScopeResourceMatcher
{
    public static function allows(array $claims, array $snapshot, array $grant, string $permission, ?object $resource): bool
    {
        $scope = $grant['data_scope'] ?? 'none';
        $condition = $grant['condition'] ?? [];
        if (!self::supportsConditions($condition)) {
            return false;
        }
        if ($resource instanceof stdClass && ($resource->collection ?? false) === true) {
            return $scope !== 'none' || ($condition['include_member_of_group'] ?? false) === true;
        }
        if ($resource === null) {
            return in_array($scope, ['company', 'holding_subtree', 'holding_all'], true)
                && ($grant['stage_scope'] ?? []) === [] && $condition === [];
        }
        $actor = $claims['actor_id'];
        $ownerField = self::ownerField($condition);
        $sameCompany = ($resource->company_id ?? null) === $claims['company_id'];
        $plan = $snapshot['departments'][$permission] ?? ['ids' => [], 'roots' => [], 'tree' => false];
        $scoped = match ($scope) {
            'own' => ($resource->{$ownerField} ?? null) === $actor,
            'coassignee' => ($resource->{$ownerField} ?? null) === $actor || in_array($actor, $resource->coassignee_ids ?? [], true),
            'department', 'department_tree' => self::matchesDepartment($plan, $resource->department_id ?? null, $resource->department_ancestors ?? []),
            'company', 'holding_subtree', 'holding_all' => true,
            default => false,
        };
        $companies = match ($scope) {
            'holding_subtree' => $snapshot['subtree_companies'],
            'holding_all' => $snapshot['visible_companies'],
            default => [$claims['company_id']],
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
            && self::allowsStage($grant['stage_scope'] ?? [], $permission, $resource);
    }

    public static function supportsConditions(array $conditions): bool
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

    public static function ownerField(array $condition): string
    {
        return match (true) {
            ($condition['task_assignee_only'] ?? false) === true => 'assignee_id',
            ($condition['task_accept_author_only'] ?? false) === true => 'author_id',
            default => 'owner_id',
        };
    }

    public static function matchesDepartment(array $plan, ?string $department, array $ancestors): bool
    {
        if ($department === null) {
            return false;
        }
        if (count($plan['ids']) <= PgDepartmentScopePlanRepository::ARRAY_LIMIT || !$plan['tree']) {
            return in_array($department, $plan['ids'], true);
        }

        return array_intersect($plan['roots'], $ancestors) !== [];
    }

    private static function allowsStage(array $stages, string $permission, object $resource): bool
    {
        if ($stages === []) {
            return true;
        }
        $rule = $stages['pipelines'][$resource->pipeline_id ?? ''] ?? $stages['default'] ?? [];
        $stage = $resource->stage ?? '';

        return in_array($stage, $rule['visible_stages'] ?? [], true)
            && (!str_ends_with($permission, '.move_stage') || in_array($resource->target_stage ?? '', $rule['move_transitions'][$stage] ?? [], true));
    }
}
