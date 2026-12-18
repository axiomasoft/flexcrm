<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Tasks\Infrastructure\Repositories;

use FlexChassis\Kernel\Database\StateMachineSqlGuard;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Problem\ProblemCategory;
use FlexCrm\Modules\Tasks\Application\Dtos\ProjectProjectionInput;
use FlexCrm\Modules\Tasks\Domain\Project\PlanningResource;
use FlexCrm\Modules\Tasks\Infrastructure\Persistence\TaskTable;
use Illuminate\Database\Connection;

final readonly class ProjectProjectionRepository
{
    public function __construct(private StateMachineSqlGuard $stateGuard) {}

    /** @param list<string> $ids */
    public function read(Connection $db, string $company, array $ids): array
    {
        return $db->table(TaskTable::Projects->qualified($db))->where('company_id', $company)
            ->whereIn('id', $ids)->get(['id', ...PlanningResource::Project->fields()])->keyBy('id')->all();
    }

    public function assertDeletable(Connection $db, string $company, string $project): void
    {
        $row = $db->table(TaskTable::Projects->qualified($db))->where(['company_id' => $company, 'id' => $project])
            ->lock('FOR UPDATE NOWAIT')->first(['id']);
        $ref = ['company_id' => $company, 'project_id' => $project];
        if (!$row || $db->table(TaskTable::Tasks->qualified($db))->where($ref)->exists()
            || $db->table(TaskTable::RecurrenceRules->qualified($db))->where($ref)->exists()) {
            throw new DomainProblem(ProblemCategory::Conflict, 'tasks.project_referenced', 'The project is missing or still in use.');
        }
    }

    public function apply(Connection $db, ProjectProjectionInput $in): void
    {
        $table = TaskTable::Projects->qualified($db);
        $key = ['company_id' => $in->companyId, 'id' => $in->projectId];
        $query = $db->table($table)->where($key);
        $current = (clone $query)->lock('FOR UPDATE NOWAIT')->first();
        if ($in->delete) {
            if (!$current || $query->delete() !== 1) {
                throw new DomainProblem(ProblemCategory::Conflict, 'projects.projection_missing', 'Project projection is missing.');
            }

            return;
        }
        $fields = array_intersect_key($in->fields, array_flip(PlanningResource::Project->fields()));
        if (!$current) {
            // Collisions on code belong to a different project and must roll back the owner transaction.
            $db->table($table)->insert($key + $fields);
        } else {
            $this->stateGuard->runGuarded('tasks.project', [$table], fn () => $query->update($fields), $db);
        }
    }
}
