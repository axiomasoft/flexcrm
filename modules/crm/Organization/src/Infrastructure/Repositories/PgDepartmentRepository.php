<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Organization\Infrastructure\Repositories;

use FlexChassis\Kernel\Problem\DomainProblem;
use FlexCrm\Modules\Organization\Domain\Problems\OrganizationProblems;
use FlexCrm\Modules\Organization\Application\Ports\DepartmentRepository;
use FlexCrm\Modules\Organization\Contracts\Data\DepartmentNode;
use FlexCrm\Modules\Organization\Contracts\PreparedDepartmentAdmission;
use FlexCrm\Modules\Organization\Infrastructure\Persistence\PgConnectionResolver;
use FlexCrm\Modules\Organization\Infrastructure\Persistence\PgHierarchySupport;
use Illuminate\Database\QueryException;

readonly class PgDepartmentRepository implements DepartmentRepository
{
    public function __construct(
        private PgConnectionResolver $connections,
    ) {}

    /** @return list<array<string, mixed>> */
    public function listNodes(
        string $company, bool $filterParent, ?string $parent, string $search,
        ?array $cursor, int $limit, PreparedDepartmentAdmission $access, bool $legacy = false,
    ): array
    {
        $query = $this->visibleNodes($company)
            ->select(['d.id', 'd.created_at', 'd.company_id', 'd.parent_id', 'd.path as path_ltree', 'd.name', 'd.code', 'd.head_user_id', 'd.sort_order'])
            ->selectRaw("(extract(epoch from d.updated_at) * 1000000)::bigint AS version");
        $access->restrict($query, 'd');
        $parents = $this->visibleNodes($company);
        $access->restrict($parents, 'd');
        $query->leftJoinSub($parents->select('d.id'), 'visible_parent', 'visible_parent.id', '=', 'd.parent_id');
        if (!$legacy) {
            $children = $this->visibleNodes($company);
            $access->restrict($children, 'd');
            $visibleChildren = $children->select('d.parent_id')->distinct();
            $query->leftJoinSub($visibleChildren, 'visible_children', 'visible_children.parent_id', '=', 'd.id')
                ->selectRaw('visible_children.parent_id IS NOT NULL AS "hasChildren"');
        }
        if ($filterParent) {
            $query->where('visible_parent.id', $parent);
        }
        if ($search !== '') {
            $query->where('d.name', 'ilike', '%'.addcslashes($search, '\\%_').'%');
        }
        $sort = $legacy ? 'd.created_at' : 'd.name';
        if ($cursor !== null) {
            $comparison = $cursor[2] ? '<' : '>';
            $query->whereRaw("($sort, d.id) $comparison (?, ?::uuid)", [$cursor[0], $cursor[1]]);
        }
        $order = ($cursor[2] ?? false) ? 'desc' : 'asc';

        return $query->orderBy($sort, $order)->orderBy('d.id', $order)->limit($limit + 1)
            ->get()->map(static fn (object $row): array => (array) $row)->all();
    }

    /** @return list<array<string, mixed>> */
    public function visibleTree(string $company, PreparedDepartmentAdmission $access): array
    {
        $query = $this->visibleNodes($company);
        $access->restrict($query, 'd');

        return $query->orderBy('d.path')->orderBy('d.id')
            ->get(['d.id', 'd.company_id', 'd.parent_id', 'd.path as path_ltree', 'd.name', 'd.code', 'd.head_user_id', 'd.sort_order'])
            ->map(static fn (object $row): array => (array) $row)->all();
    }

    /** @param list<array<string, mixed>> $rows */
    public function sanitizeAncestry(string $company, array $rows, ?PreparedDepartmentAdmission $access): array
    {
        $paths = array_values(array_unique(array_filter(array_column($rows, 'path_ltree'), 'is_string')));
        $admitted = [];
        if ($access !== null && $paths !== []) {
            $ancestors = $this->visibleNodes($company)->whereRaw(<<<'SQL'
                EXISTS (SELECT 1 FROM pg_catalog.jsonb_array_elements_text(?::jsonb) AS p(path)
                        WHERE d.path OPERATOR(ext.@>) p.path::ext.ltree)
                SQL, [json_encode($paths, JSON_THROW_ON_ERROR)]);
            $access->restrict($ancestors, 'd');
            $admitted = $ancestors->selectRaw('DISTINCT d.path::text AS path, d.id')->pluck('d.id', 'path')->all();
        }

        foreach ($rows as &$row) {
            $path = $row['path_ltree'] ?? null;
            if ($access === null || !is_string($path) || !array_key_exists('parent_id', $row)) {
                unset($row['parent_id'], $row['path_ltree']);
                continue;
            }
            $separator = strrpos($path, '.');
            $prefix = $separator === false ? null : substr($path, 0, $separator);
            $parentVisible = $prefix === null ? $row['parent_id'] === null :
                isset($admitted[$prefix]) && $admitted[$prefix] === $row['parent_id'];
            if (!$parentVisible) {
                unset($row['parent_id'], $row['path_ltree']);
                continue;
            }
            while ($prefix !== null) {
                if (!isset($admitted[$prefix])) {
                    unset($row['path_ltree']);
                    break;
                }
                $separator = strrpos($prefix, '.');
                $prefix = $separator === false ? null : substr($prefix, 0, $separator);
            }
        }
        unset($row);

        return $rows;
    }

    public function visibleNodes(string $company): \Illuminate\Database\Query\Builder
    {
        return $this->connections->connection()->table('org.org_departments as d')->useWritePdo()
            ->where('d.company_id', $company)->whereNull('d.deleted_at')
            ->whereNotExists(static function ($parent): void {
                $parent->selectRaw('1')->from('org.org_departments as archived')
                    ->whereColumn('archived.company_id', 'd.company_id')
                    ->whereNotNull('archived.deleted_at')
                    ->whereRaw('archived.path OPERATOR(ext.@>) d.path');
            });
    }

    /** Refresh ETags and trigger the existing hierarchy epoch fence after membership changes. */
    public function advanceMembershipEpoch(string $company, array $departments): int
    {
        $db = $this->connections->connection();
        $written = $db->table('org.org_departments')->where('company_id', $company)
            ->whereIn('id', $departments)->whereNull('deleted_at')->update([
                'parent_id' => $db->raw('parent_id'),
                'updated_at' => $db->raw("greatest(pg_catalog.clock_timestamp(), updated_at + interval '1 microsecond')"),
            ]);
        if ($written !== count($departments)) {
            throw OrganizationProblems::fromCode('department_preview_changed', 409);
        }

        return $this->currentOrgEpoch();
    }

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
               AND path OPERATOR(ext.<@) ?::ext.ltree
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
