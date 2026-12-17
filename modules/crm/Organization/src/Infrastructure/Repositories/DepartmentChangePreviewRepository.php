<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Organization\Infrastructure\Repositories;

use FlexCrm\Modules\Organization\Contracts\PreparedDepartmentAdmission;
use FlexCrm\Modules\Organization\Domain\Problems\OrganizationProblems;
use FlexCrm\Modules\Organization\Infrastructure\Persistence\PgConnectionResolver;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\QueryException;

final readonly class DepartmentChangePreviewRepository
{
    public function __construct(
        private PgConnectionResolver $connections,
        private PgDepartmentRepository $departments,
    ) {}

    public function department(string $company, string $id, bool $locked = false, bool $includeArchived = false): array
    {
        $query = $includeArchived
            ? $this->connections->connection()->table('org.org_departments as d')->useWritePdo()->where('d.company_id', $company)
            : $this->departments->visibleNodes($company);
        $query->where('d.id', $id)->select(['d.id', 'd.company_id', 'd.parent_id', 'd.path', 'd.head_user_id'])
            ->selectRaw('(extract(epoch from d.updated_at) * 1000000)::bigint AS version');
        if ($locked) {
            $query->lock('FOR UPDATE OF d NOWAIT');
        }

        $row = $this->withoutWaiting(static fn () => $query->first())
            ?? throw OrganizationProblems::fromCode('resource_not_found', 404);

        return (array) $row;
    }

    /** Resolve immutable scope facts on the verified company connection before preparing authority. */
    public function facts(string $company, string $id, bool $includeArchived = false): array
    {
        return $this->factsFor($this->department($company, $id, includeArchived: $includeArchived));
    }

    public function factsFor(array $department): array
    {
        $ancestors = $this->connections->connection()->table('org.org_departments')->useWritePdo()
            ->where('company_id', $department['company_id'])->whereNull('deleted_at')
            ->whereRaw('path OPERATOR(ext.@>) ?::ext.ltree', [$department['path']])->orderBy('id')->pluck('id')->all();

        return [
            'company_id' => $department['company_id'], 'department_id' => $department['id'],
            'owner_id' => $department['head_user_id'], 'department_ancestors' => $ancestors,
        ];
    }

    /** @return list<array<string, mixed>> */
    public function subtree(string $company, string $path, bool $locked): array
    {
        $query = $this->departments->visibleNodes($company)->whereRaw('d.path OPERATOR(ext.<@) ?::ext.ltree', [$path])
            ->select(['d.id', 'd.company_id', 'd.parent_id', 'd.path', 'd.head_user_id'])
            ->selectRaw('(extract(epoch from d.updated_at) * 1000000)::bigint AS version')
            ->orderBy('d.id');
        if ($locked) {
            $query->lock('FOR UPDATE OF d NOWAIT');
        }

        return $this->withoutWaiting(static fn () => $query->get())
            ->map(static fn (object $row): array => (array) $row)->all();
    }

    /** @return list<array<string, mixed>> */
    public function memberships(string $company, array $departments, ?string $user, bool $locked): array
    {
        $query = $this->connections->connection()->table('org.org_department_members as m')->useWritePdo()
            ->where('m.company_id', $company)->whereIn('m.department_id', $departments)
            ->orderBy('m.department_id')->orderBy('m.user_id');
        if ($user !== null) {
            $query->where('m.user_id', $user);
        }
        if ($locked) {
            $query->lock('FOR UPDATE OF m NOWAIT');
        }

        return $this->withoutWaiting(static fn () => $query->get(['m.id', 'm.department_id', 'm.user_id', 'm.role', 'm.is_primary']))
            ->map(static fn (object $row): array => (array) $row)->all();
    }

    public function hasMembers(string $company, string $department): bool
    {
        return $this->connections->connection()->table('org.org_department_members')->useWritePdo()
            ->where('company_id', $company)->where('department_id', $department)->exists();
    }

    /** @return list<array<string, mixed>> */
    public function currentMembershipsFor(string $company, array $users, bool $locked): array
    {
        $liveDepartments = $this->departments->visibleNodes($company)->select('d.id');
        $query = $this->connections->connection()->table('org.org_department_members as m')->useWritePdo()
            ->where('m.company_id', $company)->whereIn('m.user_id', $users)->whereIn('m.department_id', $liveDepartments)
            ->orderBy('m.department_id')->orderBy('m.user_id');
        if ($locked) {
            $query->lock('FOR UPDATE OF m NOWAIT');
        }

        return $this->withoutWaiting(static fn () => $query->get(['m.department_id', 'm.user_id', 'm.role', 'm.is_primary']))
            ->map(static fn (object $row): array => [
                'department_id' => $row->department_id, 'user_id' => $row->user_id,
                'role' => $row->role, 'is_primary' => (bool) $row->is_primary,
            ])->all();
    }

    /** @return list<array<string, mixed>> */
    public function currentDepartmentsFor(string $company, array $ids, bool $locked): array
    {
        $query = $this->departments->visibleNodes($company)->whereIn('d.id', $ids)
            ->select(['d.id', 'd.path', 'd.head_user_id'])
            ->selectRaw('(extract(epoch from d.updated_at) * 1000000)::bigint AS version')
            ->orderBy('d.id');
        if ($locked) {
            $query->lock('FOR UPDATE OF d NOWAIT');
        }

        return $this->withoutWaiting(static fn () => $query->get())->map(static fn (object $row): array => [
            'id' => $row->id, 'path' => $row->path, 'head_user_id' => $row->head_user_id, 'version' => (int) $row->version,
        ])->all();
    }

    /** @return array<string, array{id: string, full_name: string}> */
    public function activeUsers(string $company, array $users, bool $locked): array
    {
        $query = $this->connections->connection()->table('org.org_company_members as m')->useWritePdo()
            ->join('org.org_users as u', 'u.id', '=', 'm.user_id')
            ->where('m.company_id', $company)->whereIn('m.user_id', $users)
            ->whereNull('m.deleted_at')->whereNull('u.deleted_at')->where('u.status', 'active')->orderBy('u.id');
        if ($locked) {
            // Profile updates are self-only. Fence the company membership and read status in the same snapshot.
            $query->lock('FOR SHARE OF m NOWAIT');
        }

        return $this->withoutWaiting(static fn () => $query->get(['u.id', 'u.full_name']))
            ->mapWithKeys(static fn (object $row): array => [$row->id => (array) $row])->all();
    }

    /** @return list<array<string, mixed>> */
    public function users(
        string $company, string $search, ?string $department, ?array $cursor,
        int $limit, PreparedDepartmentAdmission $access, bool $legacy, bool $deputies = false,
    ): array
    {
        $query = $this->visiblePeople($company, $access);
        if ($department !== null) {
            $this->department($company, $department);
            $query->join('org.org_department_members as dm', static fn ($join) => $join
                ->on('dm.user_id', '=', 'u.id')->on('dm.company_id', '=', 'm.company_id'))
                ->where('dm.department_id', $department)->addSelect('dm.role as member_role', 'dm.is_primary');
        }
        if ($deputies) {
            $query->where('dm.role', 'deputy')->where('u.status', 'active');
        }
        if ($search !== '') {
            $query->where('u.full_name', 'ilike', '%'.addcslashes($search, '\\%_').'%');
        }
        $sort = $legacy ? 'u.created_at' : 'u.full_name';
        if ($cursor !== null) {
            $comparison = $cursor[2] ? '<' : '>';
            $query->whereRaw("($sort, u.id) $comparison (?, ?::uuid)", [$cursor[0], $cursor[1]]);
        }
        $order = ($cursor[2] ?? false) ? 'desc' : 'asc';

        return $query->addSelect('u.id', 'u.full_name', 'u.status', 'u.created_at')->orderBy($sort, $order)->orderBy('u.id', $order)->limit($limit + 1)
            ->get()->map(static fn (object $row): array => (array) $row)->all();
    }

    public function head(string $company, string $id, PreparedDepartmentAdmission $access): ?array
    {
        $row = $this->visiblePeople($company, $access)->where('u.id', $id)->where('u.status', 'active')->first(['u.id', 'u.full_name']);

        return $row === null ? null : (array) $row;
    }

    private function visiblePeople(string $company, PreparedDepartmentAdmission $access): Builder
    {
        $query = $this->connections->connection()->table('org.org_users as u')->useWritePdo()
            ->join('org.org_company_members as m', 'u.id', '=', 'm.user_id')
            ->where('m.company_id', $company)->whereNull('m.deleted_at')->whereNull('u.deleted_at');
        $access->restrict($query, 'u');

        return $query;
    }

    private function withoutWaiting(callable $query): mixed
    {
        try {
            return $query();
        } catch (QueryException $error) {
            if ((string) $error->getCode() === '55P03') {
                throw OrganizationProblems::concurrencyConflict(previous: $error);
            }
            throw $error;
        }
    }
}
