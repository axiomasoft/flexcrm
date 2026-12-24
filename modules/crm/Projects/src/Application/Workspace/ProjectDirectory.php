<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Projects\Application\Workspace;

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
     * @return array<string, object{id: string, title: string, owner_user_id: string, drive_id: ?string, chat_space_id: ?string, version: int, members: list<string>}&\stdClass>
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
        // Managed spaces are resolved exclusively by their owners. The legacy
        // adapter treats a drive ID as a folder ID and a channel as a local thread.
        $managed = $this->db->table('projects.outbox_events')->where('company_id', $actor->companyId())
            ->whereIn('project_id', array_keys($items))->whereIn('event_type', ['ensure_project_spaces', 'project_write_fence'])
            ->pluck('project_id')->flip();
        foreach ($items as $item) {
            if ($managed->has($item->id)) {
                $item->drive_id = $item->chat_space_id = null;
            }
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

    /**
     * The browser may link to a Messenger channel, but the legacy thread adapter
     * must never receive it as a local thread. Only enrich the index response.
     */
    public function withChannelLinks(array $projects): array
    {
        $actor = $this->actor;
        if (!$projects || !$actor->allows('messenger.channel.read')) {
            return $projects;
        }

        $channels = $this->db->table('projects.projects as p')
            ->join('projects.project_members as m', static fn ($join) => $join
                ->on('m.project_id', 'p.id')->on('m.company_id', 'p.company_id'))
            ->join('projects.outbox_events as e', static fn ($join) => $join
                ->on('e.project_id', 'p.id')->on('e.company_id', 'p.company_id'))
            ->whereIn('p.id', array_keys($projects))->where('p.company_id', $actor->companyId())
            ->where('p.status', 'active')->where('p.provisioning_state', 'ready')
            ->where('m.user_id', $actor->actorId())->where('m.project_role', '<>', 'external_guest')
            ->where('e.event_type', 'ensure_project_spaces')->where('e.state', 'published')
            ->whereRaw("COALESCE(p.features->'chat', 'true'::jsonb) = 'true'::jsonb")
            ->whereRaw("e.payload_jcs->'member_grants'->>m.user_id::text = m.id::text")
            ->whereRaw("e.payload_jcs #>> '{receipts,drive,drive_id}' = p.drive_id::text")
            ->whereRaw("e.payload_jcs #>> '{receipts,chat,space_id}' = p.chat_space_id::text")
            ->whereRaw("e.payload_jcs #>> '{receipts,feed,group_id}' = p.feed_group_id::text")
            ->whereNotExists(static fn (Builder $fence) => $fence->from('projects.outbox_events as f')
                ->whereColumn('f.project_id', 'p.id')->whereColumn('f.company_id', 'p.company_id')
                ->where('f.event_type', 'project_write_fence')->where('f.state', '<>', 'published'))
            ->pluck('p.chat_space_id', 'p.id');
        foreach ($channels as $id => $channel) {
            $projects[$id] = clone $projects[$id];
            $projects[$id]->chat_space_id = $channel;
        }

        return $projects;
    }

    public function create(string $title): string
    {
        abort(409, 'Use the project workspace command.');
    }

    public function membership(object $project, string $user, bool $enabled): void
    {
        abort(409, 'Use the project workspace command.');
    }
}
