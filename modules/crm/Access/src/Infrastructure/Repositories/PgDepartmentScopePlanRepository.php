<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Access\Infrastructure\Repositories;

use FlexCrm\Modules\Access\Infrastructure\AzGuard\FlexCrmAccessContext;
use FlexCrm\Modules\Access\Contracts\ScopeRules;
use Illuminate\Database\ConnectionInterface;

final class PgDepartmentScopePlanRepository
{
    public const int ARRAY_LIMIT = ScopeRules::DEPARTMENT_ARRAY_LIMIT;

    /** Current membership facts for a bound reader and verification of Organization's preimage. */
    public static function state(ConnectionInterface $db, string $company, array $users): array
    {
        $departments = $db->table('org.org_departments as d')->useWritePdo()
            ->where('d.company_id', $company)->whereNull('d.deleted_at')
            ->whereNotExists(static fn ($q) => $q->selectRaw('1')->from('org.org_departments as archived')
                ->whereColumn('archived.company_id', 'd.company_id')->whereNotNull('archived.deleted_at')
                ->whereRaw('archived.path OPERATOR(ext.@>) d.path'))
            ->orderBy('d.id')->lock('FOR SHARE OF d NOWAIT')
            ->select(['d.id', 'd.path', 'd.head_user_id'])
            ->selectRaw('(extract(epoch from d.updated_at) * 1000000)::bigint AS version')
            ->get()->mapWithKeys(static fn (object $row): array => [$row->id => (array) $row])->all();
        $members = $db->table('org.org_department_members')->useWritePdo()
            ->where('company_id', $company)->whereIn('user_id', $users)
            ->orderBy('user_id')->orderBy('department_id')->lock('FOR SHARE NOWAIT')
            ->get(['id', 'department_id', 'user_id', 'role', 'is_primary'])
            ->filter(static fn (object $row): bool => isset($departments[$row->department_id]))
            ->map(static fn (object $member): array => (array) $member)->values()->all();

        return [$departments, $members];
    }

    /** @return array{ids: list<string>, roots: list<string>, tree: bool, membership_filter: ?string} */
    public static function fetchPlan(
        ConnectionInterface $db,
        string $companyId,
        string $actorId,
        ?string $pin,
        string $filter,
        bool $tree,
    ): array {
        $roots = [$pin];
        if ($pin === null) {
            $query = $db->table('org.org_department_members as m')->useWritePdo()
                ->join('org.org_departments as d', static fn ($join) => $join->on('d.id', 'm.department_id')->on('d.company_id', 'm.company_id'))
                ->where('m.company_id', $companyId)
                ->where('m.user_id', $actorId)
                ->whereNull('d.deleted_at');
            match ($filter) {
                'lead_only' => $query->whereIn('m.role', ['head', 'deputy']),
                'primary_only' => $query->where('m.is_primary', true),
                'any_membership' => $query,
                default => throw FlexCrmAccessContext::inactive(),
            };
            $roots = $query->orderBy('m.department_id')->pluck('m.department_id')->all();
        } elseif (!$db->table('org.org_departments')->useWritePdo()
            ->where('id', $pin)
            ->where('company_id', $companyId)
            ->whereNull('deleted_at')
            ->exists()) {
            $roots = [];
        }
        $ids = $roots;
        if ($tree && $roots !== []) {
            $ids = $db->table('org.org_dept_closure')->useWritePdo()
                ->where('company_id', $companyId)
                ->whereRaw('ancestor_id = ANY(?::uuid[])', ['{'.implode(',', $roots).'}'])
                ->distinct()
                ->orderBy('descendant_id')
                ->limit(self::ARRAY_LIMIT + 1)
                ->pluck('descendant_id')
                ->all();
        }

        return self::plan($ids, $roots, $tree, $pin, $filter);
    }

    /**
     * @param list<array{department_id: string, role: string, is_primary: bool}> $memberships
     * @param array<string, string> $paths
     * @return array{ids: list<string>, roots: list<string>, tree: bool, membership_filter: ?string}
     */
    public static function planForMemberships(
        array $memberships, array $paths, ?string $pin, string $filter, bool $tree,
    ): array {
        $roots = [];
        if ($pin !== null) {
            if (isset($paths[$pin])) {
                $roots[] = $pin;
            }
        } else {
            foreach ($memberships as $member) {
                $included = match ($filter) {
                    'lead_only' => in_array($member['role'], ['head', 'deputy'], true),
                    'primary_only' => $member['is_primary'] === true,
                    'any_membership' => true,
                    default => throw FlexCrmAccessContext::inactive(),
                };
                if ($included && isset($paths[$member['department_id']])) {
                    $roots[] = $member['department_id'];
                }
            }
        }
        sort($roots, SORT_STRING);
        $ids = $roots;
        if ($tree && $roots !== []) {
            $rootPaths = array_fill_keys(array_intersect_key($paths, array_flip($roots)), true);
            $ids = [];
            ksort($paths, SORT_STRING);
            foreach ($paths as $id => $path) {
                $prefix = '';
                foreach (explode('.', $path) as $label) {
                    $prefix = $prefix === '' ? $label : $prefix.'.'.$label;
                    if (isset($rootPaths[$prefix])) {
                        $ids[] = $id;
                        break;
                    }
                }
                // One extra entry selects the ancestor predicate for large trees.
                if (count($ids) > self::ARRAY_LIMIT) {
                    break;
                }
            }
        }

        return self::plan($ids, $roots, $tree, $pin, $filter);
    }

    private static function plan(array $ids, array $roots, bool $tree, ?string $pin, string $filter): array
    {
        return [
            'ids' => $ids,
            'roots' => $roots,
            'tree' => $tree,
            'membership_filter' => $pin === null ? $filter : null,
        ];
    }
}
