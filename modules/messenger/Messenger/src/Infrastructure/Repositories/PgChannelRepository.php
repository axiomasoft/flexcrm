<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Messenger\Infrastructure\Repositories;

use FlexChassis\Kernel\Problem\{DomainProblem, ProblemCategory};
use FlexCrm\Modules\Messenger\Application\Ports\ChannelRepository;
use Illuminate\Database\DatabaseManager;
use Illuminate\Database\Query\Builder;

final readonly class PgChannelRepository implements ChannelRepository
{
    private const string SCOPES = 'messenger.channel_scopes';
    private const string CHANNELS = 'messenger.chatom_msg_channels';
    private const string MEMBERS = 'messenger.chatom_msg_members';

    public function __construct(private DatabaseManager $database) {}

    public function forMember(string $channelId, string $actorId): ?array
    {
        $row = $this->visibleChannels($actorId)->whereNull('scope.project_id')
            ->where('scope.chatom_channel_id', $channelId)->first();

        return $row === null ? null : (array) $row;
    }

    public function listForMember(string $actorId, ?string $after): array
    {
        return $this->page($this->visibleChannels($actorId)->whereNull('scope.project_id'), $after);
    }

    public function candidatesForMember(string $actorId, ?string $after): array
    {
        return $this->page($this->visibleChannels($actorId), $after);
    }

    private function page(Builder $query, ?string $after): array
    {
        if ($after !== null) {
            $query->where('scope.chatom_channel_id', '>', $after);
        }

        return $query->orderBy('scope.chatom_channel_id')->limit(50)->get()->map(static fn (object $row): array => (array) $row)->all();
    }

    public function candidate(string $channelId, string $actorId, bool $lock = false): ?array
    {
        $query = $this->visibleChannels($actorId)->where('scope.chatom_channel_id', $channelId);
        if ($lock) {
            $query->lock('FOR NO KEY UPDATE OF scope, channel NOWAIT FOR SHARE OF member NOWAIT');
        }
        try {
            $row = $query->first();
        } catch (\PDOException $error) {
            if (($error->errorInfo[0] ?? null) === '55P03') {
                throw self::conflict();
            }
            throw $error;
        }

        return $row === null ? null : (array) $row;
    }

    public function lockProject(string $company, string $project): ?string
    {
        $db = $this->database->connection('pgsql');
        if ($db->transactionLevel() !== 1 || !$db->scalar(
            'SELECT pg_catalog.pg_try_advisory_xact_lock(pg_catalog.hashtextextended(?, 0))',
            ["messenger.project:{$company}:{$project}"], false,
        )) {
            throw self::conflict();
        }

        $channel = $this->scopes()->where(['company_id' => $company, 'project_id' => $project])
            ->lock('FOR NO KEY UPDATE NOWAIT')->value('chatom_channel_id');
        // A missing or RLS-hidden binding with a prior receipt requires reconciliation, never a second channel.
        if ($channel === null && $db->table('messenger.msg_wire_commands')
            ->where('operation_name', 'messenger.spaces.ensure_project_space')
            ->whereRaw("response_data->>'projectId' = ?", [$project])->exists()) {
            throw new DomainProblem(ProblemCategory::NotFound, 'messenger.project_not_found', 'Project channel not found.');
        }

        return $channel;
    }

    public function bindProject(string $company, string $project, string $channel, string $actor): void
    {
        $this->scopes()->insert([
            'chatom_channel_id' => $channel, 'company_id' => $company, 'project_id' => $project,
            'visibility_scope' => 'company_private', 'channel_kind' => 'team_private', 'created_by' => $actor,
        ]);
    }

    public function confirmProject(string $company, string $project, string $channel, array $roster): void
    {
        $db = $this->database->connection('pgsql');
        $resource = $this->projectBinding($company, $project, $channel)->first(['channel.id']);
        $members = $db->table(self::MEMBERS)->where('channel_id', $channel)->where('actor_type', 'user')
            ->whereNull('left_at')->lock('FOR SHARE NOWAIT')->pluck('actor_id')->all();
        if (!$resource || count($members) !== count($roster) || array_diff($roster, $members)) {
            throw self::conflict();
        }
    }

    private function projectBinding(string $company, string $project, string $channel): Builder
    {
        return $this->database->connection('pgsql')->table(self::SCOPES.' as scope')
            ->join(self::CHANNELS.' as channel', 'channel.id', '=', 'scope.chatom_channel_id')
            ->where(['scope.company_id' => $company, 'scope.project_id' => $project, 'scope.chatom_channel_id' => $channel,
                'scope.visibility_scope' => 'company_private', 'scope.channel_kind' => 'team_private', 'channel.type' => 'team_private'])
            ->whereRaw("channel.extra_data->>'project_id' = ?", [$project])
            ->whereNull('channel.deleted_at')->lock('FOR NO KEY UPDATE OF scope, channel NOWAIT');
    }

    public function projectEpoch(string $project, string $channel): ?int
    {
        // The channel ACL counter is independent of CRM. Its durable fence receipts are the local lower bound.
        return $this->database->connection('pgsql')->table('messenger.msg_wire_commands')
            ->where('operation_name', 'messenger.projects.fence')
            ->whereRaw("response_data->>'projectId' = ? AND response_data->>'resourceId' = ?", [$project, $channel])
            ->selectRaw("max((response_data->>'appliedEpoch')::bigint) as epoch")->first()->epoch;
    }

    public function advanceProjectFence(string $company, string $project, string $channel, int $nextEpoch, bool $archive): void
    {
        $row = $this->projectBinding($company, $project, $channel)->first(['scope.acl_version', 'scope.is_frozen']);
        if (!$row || $nextEpoch <= ($this->projectEpoch($project, $channel) ?? 0)) {
            throw self::conflict();
        }
        if ($this->scopes()->where(['company_id' => $company, 'project_id' => $project, 'chatom_channel_id' => $channel])
            ->update(['acl_version' => $row->acl_version + 1, 'is_frozen' => $row->is_frozen || $archive]) !== 1) {
            throw self::conflict();
        }
    }

    private static function conflict(): DomainProblem
    {
        return new DomainProblem(ProblemCategory::Conflict, 'messenger.project_channel_conflict', 'Project channel changed or busy.', retryable: true);
    }

    public function register(string $channelId, ?string $companyId, string $visibility, string $kind, string $actorId): void
    {
        $scope = $this->scopes()->where('chatom_channel_id', $channelId)->first();
        if ($scope === null) {
            $this->scopes()->insertOrIgnore([
                'chatom_channel_id' => $channelId,
                'company_id' => $companyId,
                'visibility_scope' => $visibility,
                'channel_kind' => $kind,
                'is_cross_company' => $companyId === null,
                'created_by' => $actorId,
            ]);
            $scope = $this->scopes()->where('chatom_channel_id', $channelId)->first();
        }

        if ($scope === null || $scope->company_id !== $companyId || $scope->visibility_scope !== $visibility
            || $scope->channel_kind !== $kind) {
            throw new DomainProblem(ProblemCategory::Authorization, 'messenger.channel_access_denied', 'Channel access denied.', legacyCode: 'channel_access_denied');
        }
    }

    public function openCompanyDirect(string $companyId, string $channelId, string $actorId, string $recipientId): void
    {
        $database = $this->database->connection('pgsql');
        $lock = $database->selectOne('SELECT pg_try_advisory_xact_lock(pg_catalog.hashtextextended(?, 0)) AS acquired', [$channelId]);
        if ($lock->acquired !== true) {
            throw new DomainProblem(ProblemCategory::Conflict, 'messenger.direct_channel_busy', 'Direct channel provisioning is busy.', legacyCode: 'direct_channel_busy');
        }

        $channel = $database->table(self::CHANNELS)->where('id', $channelId);
        if (!$channel->exists()) {
            $now = now();
            $channel->insert([
                'id' => $channelId,
                'type' => 'company_direct',
                'created_by_type' => 'user',
                'created_by_id' => $actorId,
                'member_count' => 2,
                'frozen' => true,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
            $members = [];
            foreach ([$actorId => 'owner', $recipientId => 'member'] as $participant => $role) {
                $members[] = [
                    'id' => (string) \Illuminate\Support\Str::uuid7(),
                    'channel_id' => $channelId,
                    'actor_type' => 'user',
                    'actor_id' => $participant,
                    'channel_role' => $role,
                    'joined_at' => $now,
                    'created_at' => $now,
                    'updated_at' => $now,
                ];
            }
            $database->table(self::MEMBERS)->insert($members);
        }

        $this->register($channelId, $companyId, 'company_dm', 'company_direct', $actorId);
    }

    public function lock(string $channelId): void
    {
        $this->scopes()->where('chatom_channel_id', $channelId)->lockForUpdate()->first(['chatom_channel_id']);
    }

    public function freezeHoldingDirects(): int
    {
        return $this->scopes()
            ->where('visibility_scope', 'holding_dm')
            ->where('is_frozen', false)
            ->update(['is_frozen' => true, 'acl_version' => $this->database->connection('pgsql')->raw('acl_version + 1')]);
    }

    private function scopes(): Builder
    {
        return $this->database->connection('pgsql')->table(self::SCOPES);
    }

    private function visibleChannels(string $actorId): Builder
    {
        return $this->database->connection('pgsql')->table(self::SCOPES.' as scope')
            ->join(self::CHANNELS.' as channel', 'channel.id', '=', 'scope.chatom_channel_id')
            ->join(self::MEMBERS.' as member', 'member.channel_id', '=', 'scope.chatom_channel_id')
            ->where('member.actor_type', 'user')->where('member.actor_id', $actorId)->whereNull('member.left_at')
            // A lost project binding must never downgrade a project to an ordinary private channel.
            ->whereRaw("((scope.project_id IS NULL AND channel.extra_data->>'project_id' IS NULL)
                OR (scope.project_id::text = channel.extra_data->>'project_id' AND channel.type = 'team_private'
                    AND scope.visibility_scope = 'company_private' AND scope.channel_kind = 'team_private'))")
            ->leftJoin('messenger.msg_member_watermarks as watermark', static function ($join) use ($actorId): void {
                $join->on('watermark.chatom_channel_id', '=', 'scope.chatom_channel_id')->where('watermark.user_id', $actorId);
            })
            ->leftJoin('messenger.msg_channel_history_floors as floor', static function ($join) use ($actorId): void {
                $join->on('floor.channel_id', '=', 'scope.chatom_channel_id')->where('floor.user_id', $actorId);
            })
            ->whereNull('channel.deleted_at')
            ->select([
                'scope.chatom_channel_id as id', 'scope.company_id', 'scope.visibility_scope', 'scope.channel_kind',
                'scope.is_cross_company', 'scope.is_frozen', 'scope.acl_version', 'channel.title', 'scope.project_id',
                'member.id as membership_id', 'member.revision as membership_revision', 'member.channel_role', 'channel.frozen as chatom_frozen',
                'scope.last_message_seq', 'scope.last_message_at', 'channel.archived_at', 'channel.locked_at',
            ])->selectRaw('COALESCE(floor.history_floor, 0) AS history_floor, CASE WHEN COALESCE(watermark.last_read_seq, 0) > COALESCE(floor.history_floor, 0) THEN watermark.last_read_message_id END AS visible_watermark, GREATEST(0, scope.last_message_seq - GREATEST(COALESCE(watermark.last_read_seq, 0), COALESCE(floor.history_floor, 0))) AS unread_count');
    }
}
