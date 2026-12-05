<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Tasks\Infrastructure\Persistence\Repositories;

use FlexChassis\Kernel\Database\ScopedDatabasePort;
use FlexCrm\Modules\Tasks\Application\Dependency\Ports\DependencyRepository;
use FlexCrm\Modules\Tasks\Domain\Dependency\DependencyCycle;
use FlexCrm\Modules\Tasks\Domain\Dependency\DependencyType;

final readonly class PgDependencyRepository implements DependencyRepository
{
    public function __construct(private ScopedDatabasePort $db) {}

    public function lockCompanyGraph(string $company): void
    {
        $this->db->connection()->statement("SELECT pg_catalog.pg_advisory_xact_lock(crm.advisory_key('tsk_dep', ?::text))", [$company]);
    }

    public function countInProject(string $company, string $project): int
    {
        return $this->db->connection()->table('tasks.tsk_dependencies')
            ->where('company_id', $company)->where('project_id', $project)->count();
    }

    public function wouldCycle(string $company, string $project, string $predecessor, string $successor): bool
    {
        $rows = $this->db->connection()->select(
            'SELECT predecessor_task_id, successor_task_id FROM tasks.tsk_dependencies WHERE company_id = ? AND project_id = ?',
            [$company, $project],
            useReadPdo: false,
        );

        return DependencyCycle::wouldClose($predecessor, $successor, $rows);
    }

    public function insert(string $company, string $project, string $predecessor, string $successor, DependencyType $type, int $lag): string
    {
        return $this->db->connection()->table('tasks.tsk_dependencies')->insertGetId([
            'company_id' => $company, 'project_id' => $project,
            'predecessor_task_id' => $predecessor, 'successor_task_id' => $successor,
            'dependency_type' => $type->value, 'lag_minutes' => $lag,
        ]);
    }

    public function delete(string $company, string $project, string $predecessor, string $successor): ?string
    {
        return $this->db->connection()->selectOne(<<<'SQL'
            DELETE FROM tasks.tsk_dependencies WHERE company_id = ? AND project_id = ?
                AND predecessor_task_id = ? AND successor_task_id = ?
            RETURNING id
            SQL, [$company, $project, $predecessor, $successor], useReadPdo: false)?->id;
    }
}
