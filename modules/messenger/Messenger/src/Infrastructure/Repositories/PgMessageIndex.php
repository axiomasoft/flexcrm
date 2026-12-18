<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Messenger\Infrastructure\Repositories;

use FlexChassis\Kernel\Problem\{DomainProblem, ProblemCategory};
use FlexCrm\Modules\Messenger\Application\Ports\MessageIndex;
use Illuminate\Database\DatabaseManager;
use FlexCrm\Modules\Messenger\Domain\MessengerAccess;

final readonly class PgMessageIndex implements MessageIndex
{
    public function __construct(private DatabaseManager $database) {}

    public function findChannel(string $messageId): ?string
    {
        return $this->database->connection('pgsql')->table('messenger.chatom_msg_messages as message')
            ->join('messenger.channel_scopes as scope', 'scope.chatom_channel_id', '=', 'message.channel_id')
            ->where('message.id', $messageId)->whereNull('message.deleted_at')->where('message.status', '<>', 'hidden')
            ->value('message.channel_id');
    }

    public function record(array $channel, array $message): void
    {
        $database = $this->database->connection('pgsql');
        $database->table('messenger.channel_scopes')->where('chatom_channel_id', $channel['id'])
            ->where('last_message_seq', '<', $message['position'])->update([
                'last_message_seq' => $message['position'],
                'last_root_message_seq' => $message['position'],
                'last_message_at' => $message['created_at'],
            ]);
        $database->table('messenger.msg_search_index')->insertOrIgnore([
            'message_id' => $message['id'],
            'company_id' => $channel['company_id'],
            'space_key' => 'messenger',
            'chatom_channel_id' => $channel['id'],
            'sender_id' => $message['sender_id'],
            'visibility_scope' => $channel['visibility_scope'],
            'message_visibility' => 'internal_team',
            'body_normalized' => mb_strtolower($message['body']),
            'message_created_at' => $message['created_at'],
        ]);
    }

    public function replace(string $space, string $channel, string $message, ?string $body): void
    {
        $index = $this->database->connection('pgsql')->table('messenger.msg_search_index')
            ->where(['space_key' => $space, 'chatom_channel_id' => $channel, 'message_id' => $message]);
        if ($body === null) {
            $index->delete();
        } else {
            $index->update(['body_normalized' => mb_strtolower($body), 'updated_at' => now()]);
        }
    }

    public function reserveReaction(MessengerAccess $access, string $space, string $channel, string $message, string $emoji, bool $present, string $operationId): bool
    {
        $db = $this->database->connection('pgsql');
        if (!$db->transactionLevel()) {
            throw new \LogicException('Reaction receipts require an authorized transaction.');
        }
        $key = ['account_id' => $access->scope->accountId, 'actor_id' => $access->actorId, 'operation_id' => $operationId];
        $intent = ['company_id' => $access->companyId, 'space_key' => $space, 'channel_id' => $channel,
            'message_id' => $message, 'emoji' => $emoji, 'desired' => $present];
        $operations = $db->table('messenger.msg_channel_reaction_operations');
        if ($operations->insertOrIgnore($key + $intent) === 1) {
            return true;
        }
        $stored = $operations->where($key)->first(array_keys($intent));
        if ($stored === null || (array) $stored !== $intent) {
            throw new DomainProblem(ProblemCategory::Conflict, 'messenger.reaction_replay_conflict', 'Reaction operation replay conflict.');
        }

        return false;
    }

    public function markRead(string $channelId, string $actorId, string $messageId, ?string $projectId = null): void
    {
        $database = $this->database->connection('pgsql');
        $row = $database->table('messenger.chatom_msg_messages as message')
            ->join('messenger.channel_scopes as scope', 'scope.chatom_channel_id', '=', 'message.channel_id')
            ->join('messenger.chatom_msg_members as member', 'member.channel_id', '=', 'message.channel_id')
            ->where('member.actor_type', 'user')->where('member.actor_id', $actorId)->whereNull('member.left_at')
            ->leftJoin('messenger.msg_channel_history_floors as floor', static function ($join) use ($actorId): void {
                $join->on('floor.channel_id', '=', 'message.channel_id')->where('floor.user_id', $actorId);
            })
            ->where('scope.project_id', $projectId)
            ->whereRaw('message.position > COALESCE(floor.history_floor, 0)')
            ->where('message.channel_id', $channelId)->where('message.id', $messageId)
            ->whereNull('message.thread_root_id')->whereNull('message.deleted_at')->where('message.status', '<>', 'hidden')
            ->whereColumn('message.position', '<=', 'scope.last_message_seq')
            ->first(['message.position', 'scope.company_id']);
        if ($row === null) {
            throw new DomainProblem(ProblemCategory::NotFound, 'messenger.message_not_found', 'Message not found.', legacyCode: 'message_not_found');
        }

        $database->statement(<<<'SQL'
            INSERT INTO messenger.member_watermarks
                (company_id, chatom_channel_id, user_id, last_read_message_id, last_read_seq, last_read_root_seq, last_read_at)
            VALUES (?, ?, ?, ?, ?, ?, now())
            ON CONFLICT (chatom_channel_id, user_id) DO UPDATE SET
                last_read_message_id = EXCLUDED.last_read_message_id,
                last_read_seq = EXCLUDED.last_read_seq,
                last_read_root_seq = EXCLUDED.last_read_root_seq,
                last_read_at = EXCLUDED.last_read_at
            WHERE member_watermarks.last_read_seq < EXCLUDED.last_read_seq
            SQL, [$row->company_id, $channelId, $actorId, $messageId, $row->position, $row->position]);
    }
}
