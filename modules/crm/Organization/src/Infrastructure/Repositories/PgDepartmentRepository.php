<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Organization\Infrastructure\Repositories;

use FlexChassis\Kernel\Problem\DomainProblem;
use FlexCrm\Modules\Organization\Domain\Problems\OrganizationProblems;
use FlexCrm\Modules\Organization\Application\Ports\DepartmentRepository;
use FlexCrm\Modules\Organization\Contracts\Data\DepartmentNode;
use FlexCrm\Modules\Organization\Infrastructure\Persistence\PgConnectionResolver;
use FlexCrm\Modules\Organization\Infrastructure\Persistence\PgHierarchySupport;
use Illuminate\Database\QueryException;

readonly class PgDepartmentRepository implements DepartmentRepository
{
    public function __construct(
        private PgConnectionResolver $connections,
    ) {}

    public function findById(string $companyId, string $departmentId): ?DepartmentNode
    {
        $row = $this->connections->connection()->selectOne(
            <<<'SQL'
            SELECT id, company_id, parent_id, label, path::text AS path, name, code, head_user_id, sort_order
              FROM org.org_departments
             WHERE company_id = ? AND id = ? AND deleted_at IS NULL
            SQL,
            [$companyId, $departmentId],
            false,
        );

        return $row === null ? null : self::hydrate($row);
    }

    /**
     * @return list<DepartmentNode>
     */
    public function findSubtree(string $companyId, string $rootPath, ?int $limit = null): array
    {
        if ($limit !== null && $limit < 1) {
            throw OrganizationProblems::validationFailed('Department subtree limit must be positive.');
        }

        $sql = <<<'SQL'
            SELECT id, company_id, parent_id, label, path::text AS path, name, code, head_user_id, sort_order
              FROM org.org_departments
             WHERE company_id = ?
               AND path <@ ?::ext.ltree
               AND deleted_at IS NULL
             ORDER BY ext.nlevel(path) ASC, id ASC
            SQL;
        $params = [$companyId, $rootPath];
        if ($limit !== null) {
            $sql .= "\n             LIMIT ?";
            $params[] = $limit;
        }

        $rows = $this->connections->connection()->select($sql, $params, false);

        return array_values(array_map(self::hydrate(...), $rows));
    }

    public function insert(DepartmentNode $department): void
    {
        try {
            $this->connections->connection()->insert(
                <<<'SQL'
                INSERT INTO org.org_departments (
                    id, company_id, parent_id, label, path, name, code, head_user_id, sort_order
                ) VALUES (?, ?, ?, ?, ?::ext.ltree, ?, ?, ?, ?)
                SQL,
                [
                    $department->id,
                    $department->companyId,
                    $department->parentId,
                    $department->label,
                    $department->path,
                    $department->name,
                    $department->code,
                    $department->headUserId,
                    $department->sortOrder,
                ],
            );
        } catch (QueryException $e) {
            if ((string) $e->getCode() === '23514' && str_contains($e->getMessage(), 'org_dept_cycle_detected')) {
                throw OrganizationProblems::hierarchyCycle($e->getMessage(), $e);
            }
            throw $e;
        }
    }

    /**
     * @param  array<string, string>  $pathRewrites
     */
    public function updatePaths(string $companyId, string $movedDepartmentId, ?string $newParentId, array $pathRewrites): int
    {
        if ($pathRewrites === []) {
            return 0;
        }

        try {
            return $this->connections->connection()->update(
                <<<'SQL'
                UPDATE org.org_departments AS d
                   SET parent_id = CASE WHEN d.id = ?::uuid THEN ?::uuid ELSE d.parent_id END,
                       path = v.new_path::ext.ltree,
                       updated_at = clock_timestamp()
                  FROM pg_catalog.jsonb_to_recordset(?::jsonb) AS v(id uuid, new_path text)
                 WHERE d.company_id = ?::uuid
                   AND d.id = v.id
                   AND d.deleted_at IS NULL
                SQL,
                [
                    $movedDepartmentId,
                    $newParentId,
                    PgHierarchySupport::encodePathRewrites($pathRewrites),
                    $companyId,
                ],
            );
        } catch (QueryException $e) {
            if ((string) $e->getCode() === '23514' && str_contains($e->getMessage(), 'org_dept_cycle_detected')) {
                throw OrganizationProblems::hierarchyCycle($e->getMessage(), $e);
            }
            throw $e;
        }
    }

    public function softDelete(string $companyId, string $departmentId): bool
    {
        $affected = $this->connections->connection()->update(
            <<<'SQL'
            UPDATE org.org_departments
               SET deleted_at = clock_timestamp(),
                   updated_at = clock_timestamp()
             WHERE company_id = ? AND id = ? AND deleted_at IS NULL
            SQL,
            [$companyId, $departmentId],
        );

        return $affected > 0;
    }

    public function currentOrgEpoch(): int
    {
        return PgHierarchySupport::currentOrgEpoch($this->connections);
    }

    private static function hydrate(object|array $row): DepartmentNode
    {
        $data = (array) $row;

        return new DepartmentNode(
            id: (string) $data['id'],
            companyId: (string) $data['company_id'],
            parentId: $data['parent_id'] !== null ? (string) $data['parent_id'] : null,
            label: (string) $data['label'],
            path: (string) $data['path'],
            name: (string) $data['name'],
            code: $data['code'] !== null ? (string) $data['code'] : null,
            headUserId: $data['head_user_id'] !== null ? (string) $data['head_user_id'] : null,
            sortOrder: (int) $data['sort_order'],
        );
    }
}
