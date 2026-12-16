<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Organization\Application\Workspace;

use FlexCrm\Modules\Organization\Contracts\AccessProof;
use Illuminate\Database\Connection;

final readonly class TeamDirectory
{
    public function __construct(private Connection $db, private AccessProof $actor) {}

    public function users(): array
    {
        $query = $this->db->table('org.users as u')->join('org.company_members as m', 'u.id', '=', 'm.user_id')
            ->where('m.company_id', $this->actor->companyId())->whereNull('m.deleted_at')->whereNull('u.deleted_at')
            ->where('u.status', 'active')->where('u.seat_state', '<>', 'deactivated');
        if (! $this->actor->allows('org.users.read')) {
            $query->where('u.id', $this->actor->actorId());
        }

        return $query->orderBy('u.full_name')->get(['u.id', 'u.full_name as name'])->keyBy('id')->all();
    }

    public function departments(): array
    {
        if (! $this->actor->allows('org.departments.read')) {
            return [];
        }
        $items = $this->db->table('org.departments')->where('company_id', $this->actor->companyId())
            ->whereNull('deleted_at')->orderBy('path')->get(['id', 'name', 'parent_id'])->keyBy('id');
        $groups = $this->db->table('org.department_members')->where('company_id', $this->actor->companyId())
            ->get(['department_id', 'user_id'])->groupBy('department_id');
        foreach ($items as $item) {
            $item->members = $groups->get($item->id)?->pluck('user_id')->all() ?? [];
        }

        return $items->all();
    }
}
