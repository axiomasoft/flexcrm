<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Projects\Application\Workspace;

use FlexChassis\Kernel\Identifiers\UuidV7;
use FlexCrm\Modules\Organization\Contracts\AccessProof;
use Illuminate\Database\Connection;
use Illuminate\Database\Query\Builder;

final readonly class ProjectDirectory
{
    public function __construct(private Connection $db, private AccessProof $actor) {}

    private function query(bool $companyWide): Builder
    {
        $actor = $this->actor;
        $query = $this->db->table('projects.projects as p')
            ->where('p.company_id', $actor->companyId())->where('p.status', 'active');
        if ($companyWide) {
            $this->db->selectOne("SELECT pg_catalog.set_config('flexcrm.workspace_all_projects','on',true)");
        } else {
            $query->where(function ($q) use ($actor) {
                $q->where('p.owner_user_id', $actor->actorId())
                    ->orWhereExists(function ($members) use ($actor) {
                        $members->selectRaw('1')->from('projects.project_members as member')
                            ->whereColumn('member.company_id', 'p.company_id')
                            ->whereColumn('member.project_id', 'p.id')
                            ->where('member.user_id', $actor->actorId())
                            ->where('member.project_role', '<>', 'external_guest');
                    });
            });
        }

        return $query;
    }

    /** @return array{items: array<string, object>, total: int} */
    public function page(bool $companyWide, string $search, int $page, int $size): array
    {
        $query = $this->query($companyWide);
        if ($search !== '') {
            $query->where('p.title', 'ilike', '%'.addcslashes($search, '\\%_').'%');
        }
        $total = (clone $query)->count();

        $items = $this->items($query->forPage($page, $size), false);
        $counts = $this->db->table('projects.project_members')->where('company_id', $this->actor->companyId())
            ->whereIn('project_id', array_keys($items))->where('project_role', '<>', 'external_guest')
            ->groupBy('project_id')->selectRaw('project_id, count(*) as amount')->pluck('amount', 'project_id');
        foreach ($items as $item) {
            $item->member_count = (int) $counts->get($item->id, 0);
        }

        return ['items' => $items, 'total' => $total];
    }

    /**
     * @return array<string, object{id: string, title: string, owner_user_id: string, drive_id: string, chat_space_id: string, version: int, members: list<string>}&\stdClass>
     */
    public function visible(bool $companyWide, bool $members = true, ?string $projectId = null): array
    {
        $query = $this->query($companyWide);
        if ($projectId !== null) {
            $query->where('p.id', $projectId);
        }

        return $this->items($query, $members);
    }

    private function items(Builder $query, bool $includeMembers): array
    {
        $actor = $this->actor;
        $items = $query->orderBy('p.title')->orderBy('p.id')
            ->get(['p.id', 'p.title', 'p.owner_user_id', 'p.drive_id', 'p.chat_space_id', 'p.version'])->keyBy('id')->all();
        foreach ($items as $item) {
            $item->members = [];
        }
        if (! $includeMembers || $items === []) {
            return $items;
        }
        $members = $this->db->table('projects.project_members')->where('company_id', $actor->companyId())
            ->whereIn('project_id', array_keys($items))->where('project_role', '<>', 'external_guest')
            ->get(['project_id', 'user_id']);
        foreach ($members as $member) {
            $items[$member->project_id]->members[] = $member->user_id;
        }

        return $items;
    }

    public function create(string $title): string
    {
        abort_unless($this->actor->allows('projects.project.create'), 403);
        $id = UuidV7::generate();
        $company = $this->actor->companyId();
        $user = $this->actor->actorId();
        $code = 'P'.strtoupper(substr(str_replace('-', '', $id), -12));
        $this->db->table('projects.projects')->insert([
            'id' => $id, 'company_id' => $company, 'code' => $code, 'title' => $title,
            'kind' => 'project', 'visibility' => 'private', 'owner_user_id' => $user,
            'drive_id' => UuidV7::generate(), 'chat_space_id' => UuidV7::generate(), 'feed_group_id' => UuidV7::generate(),
        ]);
        $this->db->table('projects.project_members')->insert([
            'company_id' => $company, 'project_id' => $id, 'user_id' => $user, 'project_role' => 'project_owner',
        ]);

        return $id;
    }

    public function membership(object $project, string $user, bool $enabled): void
    {
        abort_unless($this->actor->allows('projects.member.manage') && $project->owner_user_id !== $user, 403);
        $company = $this->actor->companyId();
        $affected = $this->db->table('projects.projects')->where('id', $project->id)->where('company_id', $company)
            ->where('version', $project->version)->increment('acl_epoch', 1, ['version' => $project->version + 1]);
        abort_unless($affected === 1, 409);
        $key = ['company_id' => $company, 'project_id' => $project->id, 'user_id' => $user];
        $members = $this->db->table('projects.project_members');
        if ($enabled) {
            $members->insertOrIgnore($key + ['project_role' => 'project_member']);
        } else {
            $members->where($key)->where('project_role', 'project_member')->delete();
        }
    }
}
