<?php

declare(strict_types=1);

namespace FlexCrm\Modules\AccessControl\Infrastructure\Repositories;

use FlexCrm\Modules\AccessControl\Infrastructure\AzGuard\FlexCrmAccessContext;
use Illuminate\Database\ConnectionInterface;

final class PgDepartmentScopePlanRepository
{
    public const int ARRAY_LIMIT = 500;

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

        return [
            'ids' => $ids,
            'roots' => $roots,
            'tree' => $tree,
            'membership_filter' => $pin === null ? $filter : null,
        ];
    }
}
