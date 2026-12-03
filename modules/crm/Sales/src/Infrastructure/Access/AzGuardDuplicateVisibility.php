<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Sales\Infrastructure\Access;

use FlexChassis\Kernel\Database\ScopedDatabasePort;
use FlexCrm\Modules\Sales\Contracts\DuplicateVisibility;
use FlexCrm\Modules\Sales\Contracts\RecordType;
use InvalidArgumentException;

final readonly class AzGuardDuplicateVisibility implements DuplicateVisibility
{
    public function __construct(private ScopedDatabasePort $database) {}

    public function visibleIds(RecordType $type, array $records, array $scope): array
    {
        if (!$scope['id_readable'] || $scope['mutation'] || $scope['stage_scope'] !== [] || $records === []) {
            return [];
        }
        $condition = $scope['condition'];
        if (!self::supportsConditions($condition)
            || ($condition['task_accept_author_only'] ?? false) === true
            || ($condition['task_assignee_only'] ?? false) === true
            || ($condition['publisher_not_editor'] ?? false) === true
            || ($condition['requires_ack'] ?? false) === true) {
            return [];
        }
        $ids = array_values(array_filter(array_column($records, 'id'), 'is_string'));
        $companies = array_values(array_filter($scope['company_scope_ids'], 'is_string'));
        if ($ids === [] || $companies === []) {
            return [];
        }

        $table = match ($type) {
            RecordType::Company => 'crm.crm_companies',
            RecordType::Contact => 'crm.crm_contacts',
            default => throw new InvalidArgumentException('Unsupported duplicate entity.'),
        };
        $bindings = [self::pgUuidArray($ids), self::pgUuidArray($companies)];
        $predicate = $this->scopePredicate($scope, $bindings);
        if ($predicate === 'FALSE') {
            return [];
        }

        $rows = $this->database->connection()->select(<<<SQL
            SELECT r.id
            FROM {$table} AS r
            WHERE r.id = ANY(?::uuid[])
              AND r.archived_at IS NULL
              AND r.merged_into_id IS NULL
              AND r.company_id = ANY(?::uuid[])
              AND ({$predicate})
            SQL, $bindings, false);

        $visible = [];
        foreach ($rows as $row) {
            $visible[(string) $row->id] = true;
        }

        return $visible;
    }

    /** @param array<string, mixed> $scope @param list<string> $bindings */
    private function scopePredicate(array $scope, array &$bindings): string
    {
        return match ($scope['data_scope']) {
            'company', 'holding_subtree', 'holding_all' => 'TRUE',
            'own' => $this->bind($bindings, $scope['actor_id'], 'r.owner_id = ?::uuid'),
            'department', 'department_tree' => $this->departmentPredicate($scope['department_plan'], $bindings),
            default => 'FALSE',
        };
    }

    /** @param array<string, mixed> $plan @param list<string> $bindings */
    private function departmentPredicate(array $plan, array &$bindings): string
    {
        $ids = array_values(array_filter((array) ($plan['ids'] ?? []), 'is_string'));
        $roots = array_values(array_filter((array) ($plan['roots'] ?? []), 'is_string'));
        $tree = ($plan['tree'] ?? false) === true;
        if ($ids === []) {
            return 'FALSE';
        }
        if (count($ids) <= 500) {
            return $this->bind($bindings, self::pgUuidArray($ids), 'r.owner_department_id = ANY(?::uuid[])');
        }
        if ($roots === []) {
            return 'FALSE';
        }
        $depth = $tree ? '' : ' AND c.depth = 0';

        return $this->bind(
            $bindings,
            self::pgUuidArray($roots),
            "EXISTS (SELECT 1 FROM org.org_dept_closure AS c WHERE c.company_id = r.company_id AND c.descendant_id = r.owner_department_id AND c.ancestor_id = ANY(?::uuid[]){$depth})",
        );
    }

    /** @param array<string, mixed> $conditions */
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

    /** @param list<string> $bindings */
    private function bind(array &$bindings, string $value, string $sql): string
    {
        $bindings[] = $value;

        return $sql;
    }

    /** @param list<string> $values */
    private static function pgUuidArray(array $values): string
    {
        return '{'.implode(',', array_map(static fn (string $value): string => '"'.addcslashes($value, '\\"').'"', $values)).'}';
    }
}
