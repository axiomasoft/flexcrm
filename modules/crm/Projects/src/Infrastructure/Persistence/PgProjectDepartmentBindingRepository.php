<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Projects\Infrastructure\Persistence;

use Closure;
use FlexCrm\Modules\Projects\Domain\Contracts\ProjectDepartmentBindingRepository;
use FlexCrm\Modules\Projects\Domain\Entities\ProjectDepartmentBinding;
use Illuminate\Database\ConnectionInterface;
use stdClass;

final readonly class PgProjectDepartmentBindingRepository implements ProjectDepartmentBindingRepository
{
    /**
     * @param (Closure(): ConnectionInterface)|ConnectionInterface $db
     */
    public function __construct(
        private mixed $db,
    ) {}

    #[\NoDiscard]
    public function listByProject(string $projectId): array
    {
        $rows = $this->connection()->select(
            'SELECT id, project_id, company_id, dept_path::text AS dept_path, include_subdepartments, default_project_role, created_at
             FROM projects.project_department_bindings
             WHERE project_id = ?::uuid
             ORDER BY dept_path ASC',
            [$projectId],
        );

        $bindings = [];
        foreach ($rows as $row) {
            $bindings[] = $this->hydrate($row);
        }

        return $bindings;
    }

    public function upsertBinding(ProjectDepartmentBinding $binding): ProjectDepartmentBinding
    {
        $row = $this->connection()->selectOne(
            'INSERT INTO projects.project_department_bindings (
                id, project_id, company_id, dept_path, include_subdepartments, default_project_role
            ) VALUES (
                ?::uuid, ?::uuid, ?::uuid, ?::ext.ltree, ?, ?
            ) ON CONFLICT (project_id, dept_path) DO UPDATE
                SET include_subdepartments = EXCLUDED.include_subdepartments,
                    default_project_role = EXCLUDED.default_project_role
            RETURNING id, project_id, company_id, dept_path::text AS dept_path, include_subdepartments, default_project_role, created_at',
            [
                $binding->id,
                $binding->projectId,
                $binding->companyId,
                $binding->deptPath,
                $binding->includeSubdepartments,
                $binding->defaultProjectRole,
            ],
            false,
        );

        return $row !== null ? $this->hydrate($row) : $binding;
    }

    public function removeBinding(string $projectId, string $deptPath): bool
    {
        return $this->connection()->affectingStatement(
            'DELETE FROM projects.project_department_bindings
             WHERE project_id = ?::uuid AND dept_path OPERATOR(ext.=) ?::ext.ltree',
            [$projectId, $deptPath],
        ) > 0;
    }

    private function hydrate(mixed $row): ProjectDepartmentBinding
    {
        $data = $row instanceof stdClass ? (array) $row : (is_array($row) ? $row : (array) $row);

        return new ProjectDepartmentBinding(
            id: (string) ($data['id'] ?? ''),
            projectId: (string) ($data['project_id'] ?? ''),
            companyId: (string) ($data['company_id'] ?? ''),
            deptPath: (string) ($data['dept_path'] ?? ''),
            includeSubdepartments: (bool) ($data['include_subdepartments'] ?? true),
            defaultProjectRole: (string) ($data['default_project_role'] ?? 'project_member'),
            createdAt: (string) ($data['created_at'] ?? ''),
        );
    }

    private function connection(): ConnectionInterface
    {
        return $this->db instanceof Closure ? ($this->db)() : $this->db;
    }
}
