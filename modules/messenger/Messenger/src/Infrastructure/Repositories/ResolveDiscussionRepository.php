<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Messenger\Infrastructure\Repositories;

use Illuminate\Database\DatabaseManager;
use Illuminate\Database\Query\Builder;
use LogicException;

final readonly class ResolveDiscussionRepository
{
    private const array TABLES = [
        'messenger' => 'messenger.chatom_msg_messages',
        'entity_discussions' => 'messenger.chatom_ent_messages',
    ];

    public function __construct(private DatabaseManager $database) {}

    /** Caller holds the owner channel authorization in the current tenant transaction. */
    public function ownMessage(string $space, string $channel, string $actor, string $clientId): ?array
    {
        $message = $this->visibleMessages($space, $channel)
            ->where('sender_type', 'user')->where('sender_id', $actor)->where('client_message_id', $clientId)
            ->first(['id', 'channel_id', 'sender_id', 'sender_type', 'body', 'position', 'client_message_id', 'reply_to_id', 'created_at']);

        return $message === null ? null : (array) $message;
    }

    public function ordinaryWatermark(string $channel, string $actor): ?string
    {
        return $this->database->connection('pgsql')->table('messenger.msg_member_watermarks')
            ->where('chatom_channel_id', $channel)->where('user_id', $actor)->useWritePdo()->value('last_read_message_id');
    }

    public function entityState(string $channel, string $company, string $actor): ?object
    {
        return $this->database->connection('pgsql')->table('messenger.chatom_ent_channels as channel')
            ->join('messenger.entity_channels as binding', 'binding.chatom_channel_id', '=', 'channel.id')
            ->leftJoin('messenger.entity_subscriptions as subscriber', static function ($join) use ($actor): void {
                $join->on('subscriber.company_id', '=', 'binding.company_id')
                    ->on('subscriber.chatom_channel_id', '=', 'binding.chatom_channel_id')->where('subscriber.user_id', $actor);
            })
            ->where('binding.company_id', $company)->where('channel.id', $channel)
            ->whereNull('channel.deleted_at')->useWritePdo()
            ->first(['channel.frozen', 'channel.archived_at', 'channel.locked_at', 'subscriber.last_read_message_id']);
    }

    public function markDiscussionRead(string $company, string $channel, string $actor, string $message, int $aclVersion): bool
    {
        $position = $this->visibleMessages('entity_discussions', $channel)->where('id', $message)->value('position');
        if ($position === null) {
            return false;
        }

        $this->database->connection('pgsql')->statement(<<<'SQL'
            INSERT INTO messenger.entity_subscriptions
                (company_id, chatom_channel_id, user_id, subscription_reason, is_following, last_acl_version, last_read_message_id, last_read_seq)
            VALUES (?, ?, ?, 'manual', false, ?, ?, ?)
            ON CONFLICT (company_id, chatom_channel_id, user_id) DO UPDATE SET
                last_read_message_id = EXCLUDED.last_read_message_id, last_read_seq = EXCLUDED.last_read_seq
            WHERE entity_subscriptions.binding_state = 'active'
              AND entity_subscriptions.last_read_seq < EXCLUDED.last_read_seq
            SQL, [$company, $channel, $actor, $aclVersion, $message, $position]);

        return true;
    }

    private function visibleMessages(string $space, string $channel): Builder
    {
        $database = $this->database->connection('pgsql');
        if ($database->transactionLevel() === 0) {
            throw new LogicException('Discussion resolution requires the tenant transaction.');
        }

        return $database->table(self::TABLES[$space] ?? throw new LogicException('Invalid discussion space.'))
            ->useWritePdo()->where('channel_id', $channel)->whereNull('deleted_at')
            ->whereIn('status', ['sent', 'delivered', 'read']);
    }
}
