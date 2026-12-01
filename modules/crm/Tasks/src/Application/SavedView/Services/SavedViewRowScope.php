<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Tasks\Application\SavedView\Services;

use FlexCrm\Modules\AccessControl\Contracts\PreparedAuthorization;
use FlexCrm\Modules\Tasks\Domain\SavedView\SavedViewTarget;
use FlexCrm\Modules\Tasks\Domain\SavedView\SavedViewVisibility;

final class SavedViewRowScope
{
    /** @param list<int|string> $bindings */
    public function predicate(SavedViewTarget $target, PreparedAuthorization $auth, SavedViewVisibility $snapshot, array &$bindings): string
    {
        if ($auth->mutation || ($target === SavedViewTarget::Task && $auth->stageScope !== []) || array_diff(array_keys($auth->condition),
            ['dept_membership_filter', 'tree_from_all_memberships', 'include_member_of_group', 'task_assignee_only']) !== []
            || ($target === SavedViewTarget::Task ? $auth->permission !== 'tsk.task.view'
                : !preg_match('/\Asp\.[a-z][a-z0-9_]{0,62}\.view\z/', $auth->permission))) {
            return 'FALSE';
        }
        $ownerField = $target === SavedViewTarget::Task ? 'assignee_id' : 'owner_id';
        $bindings[] = self::pgArray($auth->companyScopeIds);
        $scope = match ($auth->dataScope) {
            'company', 'holding_all', 'holding_subtree' => 'TRUE',
            'own' => $this->bind($bindings, $auth->actorId, "r.{$ownerField} = ?::uuid"),
            'coassignee' => $target === SavedViewTarget::Task
                ? $this->coassignee($ownerField, $auth->actorId, $bindings) : 'FALSE',
            'department', 'department_tree' => $this->departments($auth, $snapshot, $bindings),
            default => 'FALSE',
        };
        if ($target === SavedViewTarget::Task && ($auth->condition['include_member_of_group'] ?? false) === true
            && $snapshot->memberGroupIds !== []) {
            array_push($bindings, $auth->companyId, self::pgArray($snapshot->memberGroupIds));
            $scope = "({$scope}) OR (r.company_id = ?::uuid AND EXISTS (
                SELECT 1 FROM tasks.tsk_projects p WHERE p.company_id = r.company_id AND p.id = r.project_id
                    AND p.group_id = ANY(?::uuid[])))";
        }
        if (($auth->condition['task_assignee_only'] ?? false) === true) {
            $scope = '('.$scope.') AND '.($target === SavedViewTarget::Task
                ? $this->bind($bindings, $auth->actorId, 'r.assignee_id = ?::uuid') : 'FALSE');
        }

        $where = 'r.company_id = ANY(?::uuid[]) AND ('.$scope.')';
        if ($target === SavedViewTarget::ProcessRecord) {
            $bindings[] = explode('.', $auth->permission)[1];
            $where .= ' AND EXISTS (SELECT 1 FROM tasks.proc_custom_entities e
                WHERE e.company_id = r.company_id AND e.id = r.entity_def_id AND e.slug = ?)';
            if ($auth->stageScope !== []) {
                $bindings[] = json_encode($auth->stageScope, JSON_THROW_ON_ERROR);
                $where .= <<<'SQL'
                    AND EXISTS (
                        SELECT 1 FROM (SELECT ?::jsonb AS scope) grant_scope
                        CROSS JOIN LATERAL (
                            SELECT COALESCE(NULLIF(scope -> 'pipelines' -> (r.entity_def_id::text), 'null'::jsonb),
                                            scope -> 'default') -> 'visible_stages' AS stages
                        ) rule
                        WHERE jsonb_typeof(rule.stages) = 'array' AND jsonb_exists(rule.stages, r.stage_id::text)
                    )
                    SQL;
            }
        }

        return $where;
    }

    /** @param list<int|string> $bindings */
    private function coassignee(string $owner, string $actor, array &$bindings): string
    {
        array_push($bindings, $actor, $actor);

        return "r.{$owner} = ?::uuid OR EXISTS (SELECT 1 FROM tasks.tsk_task_coassignees c
            WHERE c.company_id = r.company_id AND c.task_id = r.id AND c.user_id = ?::uuid)";
    }

    /** @param list<int|string> $bindings */
    private function departments(PreparedAuthorization $auth, SavedViewVisibility $snapshot, array &$bindings): string
    {
        $ids = $auth->departmentPlan['ids'] ?? [];
        if (count($ids) <= 500) {
            return $this->bind($bindings, self::pgArray($ids), 'r.department_id = ANY(?::uuid[])');
        }
        if ($snapshot->departmentPaths === [] || ($auth->departmentPlan['tree'] ?? false) !== true) {
            return 'FALSE';
        }

        return $this->bind($bindings, self::pgArray($snapshot->departmentPaths),
            'EXISTS (SELECT 1 FROM org.org_departments d WHERE d.id = r.department_id AND d.company_id = r.company_id
                AND d.deleted_at IS NULL AND d.path OPERATOR(ext.<@) ANY(?::ext.ltree[]))');
    }

    /** @param list<int|string> $bindings */
    private function bind(array &$bindings, string $value, string $sql): string
    {
        $bindings[] = $value;

        return $sql;
    }

    /** @param list<string> $values */
    private static function pgArray(array $values): string
    {
        return '{'.implode(',', array_map(static fn (string $value): string => '"'.addcslashes($value, "\\\"").'"', $values)).'}';
    }
}
