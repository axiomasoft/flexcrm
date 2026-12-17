<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Tasks\Application\Queries;

use Closure;
use FlexCrm\Modules\Tasks\Infrastructure\Persistence\TaskTable;
use FlexChassis\Kernel\Database\ScopedDatabasePort;
use FlexCrm\Modules\Access\Contracts\FieldPolicyEnforcer;
use FlexCrm\Modules\Access\Contracts\FieldPolicyMode;
use FlexCrm\Modules\Access\Contracts\ResolvedFieldPolicy;

final readonly class DepartmentTaskImpactQuery
{
    public function __construct(private ScopedDatabasePort $database, private FieldPolicyEnforcer $fields) {}

    /** @return array<string,int> Visible unassigned task IDs and versions */
    public function unassigned(array $departmentIds, ResolvedFieldPolicy $policy, Closure $allows): array
    {
        if (!$policy->mode('id')->covers(FieldPolicyMode::ReadOnly)
            || !$policy->mode('assignee_id')->covers(FieldPolicyMode::ReadOnly)) {
            return [];
        }
        // The current task owner requires an assignee. Never infer absence from a masked DTO.
        $db = $this->database->connection();
        $rows = $db->table(TaskTable::Tasks->qualified($db))->useWritePdo()
            ->where('company_id', $this->database->scope()->scopeId)->whereIn('department_id', $departmentIds)
            ->whereNull('assignee_id')->whereNull('deleted_at')->orderBy('id')->lock('FOR SHARE NOWAIT')
            ->get(['id', 'company_id', 'department_id', 'assignee_id', 'author_id', 'version']);
        $versions = [];
        foreach ($rows as $row) {
            if (!$allows((array) $row)) {
                continue;
            }
            $visible = $this->fields->projectRead($policy, ['id' => $row->id, 'assignee_id' => $row->assignee_id]);
            if (($visible['id'] ?? null) === $row->id && array_key_exists('assignee_id', $visible) && $visible['assignee_id'] === null) {
                $versions[$row->id] = (int) $row->version;
            }
        }

        return $versions;
    }
}
