<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Access\Contracts;

/** Shared semantics for point checks, batch decisions and query adapters. */
final class ScopeRules
{
    public const int DEPARTMENT_ARRAY_LIMIT = 500;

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

    public static function allowsStage(array $stages, object $resource, bool $move): bool
    {
        if ($stages === []) {
            return true;
        }

        $stage = $resource->stage ?? null;
        $pipelines = $stages['pipelines'] ?? [];
        $pipeline = $resource->pipeline_id ?? null;
        if (!is_string($stage) || $stage === '' || !is_array($pipelines)
            || ($pipelines !== [] && (!is_string($pipeline) || $pipeline === ''))) {
            return false;
        }
        $rule = $pipelines !== [] && array_key_exists($pipeline, $pipelines)
            ? $pipelines[$pipeline] : ($stages['default'] ?? null);
        if (!is_array($rule['visible_stages'] ?? null) || !in_array($stage, $rule['visible_stages'], true)) {
            return false;
        }
        if (!$move) {
            return true;
        }

        $targets = $rule['move_transitions'][$stage] ?? null;

        return is_array($targets) && is_string($resource->target_stage ?? null)
            && in_array($resource->target_stage, $targets, true);
    }
}
