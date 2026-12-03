<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Messenger\Infrastructure\Repositories;

use FlexChassis\Kernel\Problem\{DomainProblem, ProblemCategory};
use FlexCrm\Modules\Messenger\Application\Ports\ChannelRepository;
use Illuminate\Database\DatabaseManager;
use Illuminate\Database\Query\Builder;

final readonly class PgChannelRepository implements ChannelRepository
{
    private const string SCOPES = 'messenger.msg_channel_scopes';
    private const string CHANNELS = 'messenger.chatom_msg_channels';
    private const string MEMBERS = 'messenger.chatom_msg_members';

    public function __construct(private DatabaseManager $database) {}

    public function forMember(string $channelId, string $actorId): ?array
    {
        $row = $this->visibleChannels($actorId)->where('scope.chatom_channel_id', $channelId)->first();

        return $row === null ? null : (array) $row;
    }

    public function listForMember(string $actorId, ?string $after): array
    {
        $query = $this->visibleChannels($actorId);
        if ($after !== null) {
            $query->where('scope.chatom_channel_id', '>', $after);
        }

        return $query->orderBy('scope.chatom_channel_id')->limit(50)->get()->map(static fn (object $row): array => (array) $row)->all();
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
            ->whereExists(static function (Builder $query) use ($actorId): void {
                $query->selectRaw('1')->from(self::MEMBERS.' as member')
                    ->whereColumn('member.channel_id', 'scope.chatom_channel_id')
                    ->where('member.actor_type', 'user')->where('member.actor_id', $actorId)->whereNull('member.left_at');
            })
            ->leftJoin('messenger.msg_member_watermarks as watermark', static function ($join) use ($actorId): void {
                $join->on('watermark.chatom_channel_id', '=', 'scope.chatom_channel_id')->where('watermark.user_id', $actorId);
            })
            ->whereNull('channel.deleted_at')
            ->select([
                'scope.chatom_channel_id as id', 'scope.company_id', 'scope.visibility_scope', 'scope.channel_kind',
                'scope.is_cross_company', 'scope.is_frozen', 'scope.acl_version', 'channel.title',
                'scope.last_message_seq', 'scope.last_message_at', 'channel.archived_at', 'channel.locked_at',
            ])->selectRaw('GREATEST(0, scope.last_message_seq - COALESCE(watermark.last_read_seq, 0)) AS unread_count');
    }
}
