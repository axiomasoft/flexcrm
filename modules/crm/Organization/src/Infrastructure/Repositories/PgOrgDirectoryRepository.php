<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Organization\Infrastructure\Repositories;

use FlexCrm\Modules\Organization\Application\Ports\OrgDirectoryRepositoryPort;
use FlexCrm\Modules\Organization\Infrastructure\Persistence\PgConnectionResolver;
use Illuminate\Database\Query\Builder;

final readonly class PgOrgDirectoryRepository implements OrgDirectoryRepositoryPort
{
    private const array COLLECTIONS = [
        'companies' => ['org.org_companies', ['entry.id', 'entry.created_at', 'entry.updated_at', 'parent_company_id as parent_id', 'path as path_ltree',
            'entry.kind', 'entry.name', 'entry.short_name', 'entry.is_holding_root', 'entry.is_primary', 'entry.quota_freeze_status']],
        'departments' => ['org.org_departments', ['entry.id', 'entry.created_at', 'entry.updated_at', 'entry.company_id', 'entry.parent_id', 'path as path_ltree',
            'entry.name', 'entry.code', 'entry.head_user_id', 'entry.sort_order']],
        'users' => ['org.org_users', ['entry.id', 'entry.created_at', 'entry.full_name', 'entry.status']],
    ];

    public function __construct(private PgConnectionResolver $connections) {}

    public function page(string $collection, ?array $cursor, int $limit): array
    {
        return array_map($this->row(...), $this->select($this->query($collection), 'entry.created_at', 'entry.id', $cursor, $limit));
    }

    public function tree(string $collection): array
    {
        return $this->query($collection)->orderBy('entry.path')->orderBy('entry.id')->get()->map($this->row(...))->all();
    }

    public function one(string $collection, string $id, bool $lock = false): ?array
    {
        $query = $this->query($collection)->where('entry.id', $id);
        if ($lock) {
            $query->lockForUpdate();
        }
        $row = $query->first();
        return $row === null ? null : $this->row($row);
    }

    public function profile(string $actorId, array $fields): ?object
    {
        return $this->connections->connection()->table('org.org_users')->where('id', $actorId)
            ->where('status', 'active')->whereNull('deleted_at')->first($fields);
    }

    public function memberStatus(string $actorId, bool $lock): ?object
    {
        $query = $this->connections->connection()->table('org.org_users')->where('id', $actorId)->whereNull('deleted_at');
        if ($lock) {
            $query->sharedLock();
        }
        return $query->first(['status', 'seat_state']);
    }

    public function settingsChangedAt(string $companyId, string $actorId): ?string
    {
        $db = $this->connections->connection();
        return $db->table('org.org_settings')->whereIn('setting_key', ['locale', 'org.cross_company_dm_enabled'])
            ->where(static function ($query) use ($companyId, $actorId): void {
                $query->where('scope_level', 'account')->orWhere(static function ($scoped) use ($companyId, $actorId): void {
                    $scoped->where('company_id', $companyId)
                        ->where(static fn ($users) => $users->whereNull('user_id')->orWhere('user_id', $actorId));
                });
            })->max('updated_at');
    }

    public function entitlement(string $accountId, bool $includeHierarchy = false): ?object
    {
        if (!$includeHierarchy) {
            return $this->connections->connection()->table('org.org_entitlement_cache')->where('id', 1)
                ->where('account_id', $accountId)->first(['payload_jcs', 'key_id', 'ed25519_sig']);
        }

        return $this->connections->connection()->selectOne(
            'SELECT e.payload_jcs, e.ed25519_sig, e.key_id, t.hierarchy_epoch
               FROM org.org_entitlement_cache e CROSS JOIN org.org_tree_meta t
              WHERE e.id = 1 AND e.account_id = ? AND t.id = 1',
            [$accountId],
            false,
        );
    }

    public function wireAuthority(string $accountId, string $actorId, int $timeoutMs): array
    {
        $db = $this->connections->connection();
        $db->selectOne("SELECT pg_catalog.set_config('statement_timeout', ?, true)",
            [(string) $timeoutMs], false);
        $membership = $db->table('org.org_users')->where('id', $actorId)
            ->where('status', 'active')->where('seat_state', '!=', 'deactivated')->whereNull('deleted_at')->exists();
        $epoch = $db->table('org.org_entitlement_cache')->where('id', 1)->where('account_id', $accountId)->value('policy_epoch');
        return [
            'active' => $membership,
            'policy_epoch' => (int) $epoch,
            'org_epoch' => $this->hierarchyEpoch(),
        ];
    }

    public function hierarchyEpoch(): int
    {
        return (int) $this->connections->connection()->table('org.org_tree_meta')->where('id', 1)->value('hierarchy_epoch');
    }

    public function subtree(?string $rootId): ?array
    {
        $db = $this->connections->connection();
        $query = $db->table('org.org_companies')->whereNull('deleted_at');
        if ($rootId !== null) {
            $root = (clone $query)->where('id', $rootId)->value('path');
            if ($root === null) {
                return null;
            }
            $query->whereRaw('path OPERATOR(ext.<@) CAST(? AS ext.ltree)', [$root]);
        }

        return $query->orderBy('path')->orderBy('id')
            ->get(['id', 'parent_company_id as parent_id', 'path as path_ltree', 'kind', 'quota_freeze_status'])
            ->map(static fn (object $row): array => [
                'id' => $row->id, 'parent_id' => $row->parent_id, 'path_ltree' => $row->path_ltree,
                'kind' => $row->kind, 'is_read_only' => $row->quota_freeze_status !== 'active',
            ])->all();
    }

    public function userContext(string $identity): ?array
    {
        $db = $this->connections->connection();
        $companies = $db->table('org.org_company_members')->where('user_id', $identity)->whereNull('deleted_at')
            ->orderBy('company_id')->pluck('company_id')->all();
        $status = $companies === [] ? null : $db->table('org.org_users')->where('id', $identity)->whereNull('deleted_at')->value('status');
        if ($status === null) {
            return null;
        }
        $departments = $db->table('org.org_department_members as member')
            ->join('org.org_departments as dept', static fn ($join) => $join->on('dept.id', '=', 'member.department_id')
                ->on('dept.company_id', '=', 'member.company_id'))
            ->where('member.user_id', $identity)->whereIn('member.company_id', $companies)->whereNull('dept.deleted_at')
            ->orderBy('member.department_id')->get(['member.department_id', 'member.role as member_role', 'member.is_primary', 'dept.path as path_ltree']);

        return ['status' => $status, 'company_ids' => $companies,
            'department_memberships' => $departments->map(static fn (object $row): array => get_object_vars($row))->all()];
    }

    private function select(Builder $query, string $sort, string $id, ?array $cursor, int $limit): array
    {
        $descending = $cursor[2] ?? false;
        if ($cursor !== null) {
            $operator = $descending ? '<' : '>';
            $query->where(function (Builder $where) use ($sort, $id, $operator, $cursor): void {
                $where->where($sort, $operator, $cursor[0])->orWhere(
                    static fn (Builder $tie) => $tie->where($sort, $cursor[0])->where($id, $operator, $cursor[1]),
                );
            });
        }
        $direction = $descending ? 'desc' : 'asc';

        return $query->orderBy($sort, $direction)->orderBy($id, $direction)->limit($limit + 1)->get()->all();
    }

    private static function visibleUser(Builder $query): void
    {
        $query->whereExists(static function (Builder $member): void {
            $member->from('org.org_company_members as membership')->whereColumn('membership.user_id', 'entry.id')
                ->whereNull('membership.deleted_at')
                ->whereRaw("membership.company_id = ANY ((SELECT COALESCE(NULLIF(pg_catalog.current_setting('flexcrm.visible_company_ids', true), ''), '{}')::uuid[])::uuid[])");
        });
    }

    private function query(string $collection): Builder
    {
        [$table, $columns] = self::COLLECTIONS[$collection];
        $query = $this->connections->connection()->table($table.' as entry')->select($columns)->whereNull('entry.deleted_at');
        if ($collection === 'users') {
            self::visibleUser($query);
        }

        return $query;
    }

    private function row(object $row): array
    {
        $values = get_object_vars($row);
        if (isset($values['quota_freeze_status'])) {
            $values['is_read_only'] = $values['quota_freeze_status'] !== 'active';
        }
        if (isset($values['updated_at'])) {
            $values['version'] = (int) (new \DateTimeImmutable($values['updated_at']))->format('Uu');
        }

        return $values;
    }
}
