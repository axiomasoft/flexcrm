<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Access\Infrastructure\Repositories;

use FlexCrm\Modules\Access\Application\Ports\ResourceAclRepository;
use Illuminate\Database\Connection;
use Illuminate\Database\Query\Builder;

final readonly class PgResourceAclRepository implements ResourceAclRepository
{
    private const array TASK_TABLE_NAMES = [
        'tasks' => 'tsk_tasks',
        'projects' => 'tsk_projects',
        'task_coassignees' => 'tsk_task_coassignees',
    ];

    public function fetchResources(object $db, string $type, array $ids, string $actorId): ?array
    {
        assert($db instanceof Connection);
        $query = $this->resourcesQuery($db, $type, $ids, $actorId);
        if ($query === null) {
            return null;
        }

        return $query->get()
            ->groupBy('resource_id')
            ->map(static fn ($group): array => $group->all())
            ->all();
    }

    public function resourceExistsInCompany(object $db, string $type, string $id, string $companyId, string $actorId): ?bool
    {
        assert($db instanceof Connection);
        $query = $this->resourcesQuery($db, $type, [$id], $actorId);
        if ($query === null) {
            return null;
        }
        $companyColumn = $type === 'org_company' ? 'entity.id' : 'entity.company_id';

        return $query->where($companyColumn, $companyId)->exists();
    }

    public function fetchAclRows(object $db, string $type, array $ids): array
    {
        assert($db instanceof Connection);

        return $db->table('access.acc_resource_acls')
            ->where('resource_type', $type)
            ->whereIn('resource_id', $ids)
            ->select('company_id', 'resource_id', 'subject_type', 'subject_id', 'access_level')
            ->selectRaw('(expires_at IS NULL OR expires_at > pg_catalog.statement_timestamp()) AS active')
            ->get()
            ->groupBy(static fn (object $entry): string => $entry->company_id.':'.$entry->resource_id)
            ->map(static fn ($group): array => $group->all())
            ->all();
    }

    public function fetchActiveEntityAclEntries(object $db, string $companyId, string $type, string $id): array
    {
        assert($db instanceof Connection);

        return $db->table('access.acc_resource_acls')
            ->where('resource_type', $type)
            ->whereIn('resource_id', [$id])
            ->where('company_id', $companyId)
            ->whereRaw('(expires_at IS NULL OR expires_at > pg_catalog.statement_timestamp())')
            ->orderBy('subject_type')
            ->orderBy('subject_id')
            ->get(['subject_type', 'subject_id', 'access_level'])
            ->all();
    }

    public function fetchActorDepartmentsByCompany(object $db, string $actorId): array
    {
        assert($db instanceof Connection);

        return $this->departmentsQuery($db)
            ->where('member.user_id', $actorId)
            ->get(['member.company_id', 'member.department_id'])
            ->groupBy('company_id')
            ->map(static fn ($group): array => $group->pluck('department_id')->all())
            ->all();
    }

    public function fetchActorGroupsByCompany(object $db, string $actorId, array $groupIds): array
    {
        assert($db instanceof Connection);
        if ($groupIds === []) {
            return [];
        }

        // Group subjects resolve only against the tenant-local membership closure, maintained by the owning projection.
        return $db->table('access.acc_node_ancestors')
            ->where('resource_type', 'group_membership')
            ->where('descendant_id', $actorId)
            ->where('depth', 1)
            ->whereIn('ancestor_id', $groupIds)
            ->get(['company_id', 'ancestor_id'])
            ->groupBy('company_id')
            ->map(static fn ($group): array => $group->pluck('ancestor_id')->all())
            ->all();
    }

    public function fetchResourceDepartments(object $db, string $type, array $resourcesById, array $ids): array
    {
        assert($db instanceof Connection);
        $departments = [];
        if ($type === 'org_user') {
            $members = $this->departmentsQuery($db)
                ->whereIn('member.user_id', $ids)
                ->get(['member.company_id', 'member.user_id as resource_id', 'member.department_id']);
            foreach ($members as $member) {
                $departments[$member->company_id.':'.$member->resource_id][] = $member->department_id;
            }

            return $departments;
        }
        foreach ($resourcesById as $rows) {
            foreach ($rows as $row) {
                if (isset($row->department_id)) {
                    $departments[$row->company_id.':'.$row->resource_id][] = $row->department_id;
                }
            }
        }

        return $departments;
    }

    private function resourcesQuery(Connection $db, string $type, array $ids, string $actorId): ?Builder
    {
        return match ($type) {
            'org_company' => $db->table('org.org_companies as entity')->whereIn('entity.id', $ids)->whereNull('entity.deleted_at')
                ->select('entity.id as resource_id', 'entity.id as company_id'),
            'org_department' => $db->table('org.org_departments as entity')->whereIn('entity.id', $ids)->whereNull('entity.deleted_at')
                ->select('entity.id as resource_id', 'entity.company_id', 'entity.id as department_id', 'entity.head_user_id as owner_id'),
            'org_user' => $db->table('org.org_company_members as entity')
                ->join('org.org_users as person', 'person.id', '=', 'entity.user_id')
                ->whereIn('entity.user_id', $ids)->whereNull('entity.deleted_at')->whereNull('person.deleted_at')
                ->select('entity.user_id as resource_id', 'entity.company_id', 'entity.user_id as owner_id'),
            'crm_deal' => self::hasRelation($db, 'crm.crm_deals')
                ? $db->table('crm.crm_deals as entity')->leftJoin('crm.crm_stages as stage', static fn ($join) =>
                    $join->on('stage.id', '=', 'entity.stage_id')->on('stage.company_id', '=', 'entity.company_id'))
                    ->whereIn('entity.id', $ids)->whereNull('entity.archived_at')
                    ->select('entity.id as resource_id', 'entity.company_id', 'entity.owner_id', 'entity.owner_department_id as department_id', 'entity.pipeline_id', 'stage.code as stage')
                : null,
            'tsk_task' => $this->taskResourcesQuery($db, $ids, $actorId),
            default => null,
        };
    }

    private function taskResourcesQuery(Connection $db, array $ids, string $actorId): ?Builder
    {
        $relations = $db->select(<<<'SQL'
            SELECT t.relname FROM pg_catalog.pg_class t
            JOIN pg_catalog.pg_namespace n ON n.oid = t.relnamespace
            WHERE n.nspname = 'tasks' AND t.relkind IN ('r', 'p') AND t.relname IN (?, ?, ?, ?, ?, ?)
            SQL, [...array_keys(self::TASK_TABLE_NAMES), ...array_values(self::TASK_TABLE_NAMES)], false);
        $physical = array_fill_keys(array_column($relations, 'relname'), true);
        $tables = [];
        foreach (self::TASK_TABLE_NAMES as $current => $previous) {
            if (isset($physical[$current])) {
                $tables[$current] = 'tasks.'.$current;
            } elseif (isset($physical[$previous])) {
                $tables[$current] = 'tasks.'.$previous;
            } else {
                return null;
            }
        }

        return $db->table($tables['tasks'].' as entity')->useWritePdo()
            ->leftJoin($tables['projects'].' as project', static fn ($join) =>
                $join->on('project.id', '=', 'entity.project_id')->on('project.company_id', '=', 'entity.company_id'))
            ->whereIn('entity.id', $ids)
            ->select('entity.id as resource_id', 'entity.company_id', 'entity.author_id', 'entity.assignee_id as owner_id', 'entity.department_id', 'project.group_id')
            ->selectRaw('EXISTS (SELECT 1 FROM '.$tables['task_coassignees'].' co WHERE co.company_id = entity.company_id AND co.task_id = entity.id AND co.user_id = ?) AS coassigned', [$actorId]);
    }

    private function departmentsQuery(Connection $db): Builder
    {
        return $db->table('org.org_department_members as member')
            ->join('org.org_departments as department', static fn ($join) =>
                $join->on('department.id', '=', 'member.department_id')->on('department.company_id', '=', 'member.company_id'))
            ->whereNull('department.deleted_at');
    }

    private static function hasRelation(Connection $db, string $table): bool
    {
        return $db->scalar('SELECT pg_catalog.to_regclass(?) IS NOT NULL', [$table], false) === true;
    }
}
