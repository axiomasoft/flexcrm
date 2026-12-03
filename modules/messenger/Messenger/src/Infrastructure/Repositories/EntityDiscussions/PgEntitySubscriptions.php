<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Messenger\Infrastructure\Repositories\EntityDiscussions;

use FlexCrm\Modules\Messenger\Application\Ports\EntityDiscussions\EntitySubscriptions;
use FlexCrm\Modules\Messenger\Domain\EntityDiscussions\EntityChannel;
use FlexCrm\Modules\Messenger\Domain\MessengerAccess;
use Illuminate\Database\DatabaseManager;

final readonly class PgEntitySubscriptions implements EntitySubscriptions
{
    public function __construct(private DatabaseManager $database) {}

    public function seed(string $company, EntityChannel $channel, array $subscribers): void
    {
        foreach ($subscribers as $user => $reason) {
            $this->subscribe($company, $channel, $user, $reason);
        }
    }

    public function subscribe(string $company, EntityChannel $channel, string $user, string $reason = 'manual'): void
    {
        $this->database->connection('pgsql')->statement(<<<'SQL'
            INSERT INTO messenger.msg_entity_subscriptions (company_id, chatom_channel_id, user_id, subscription_reason)
            VALUES (?, ?, ?, ?)
            ON CONFLICT (company_id, chatom_channel_id, user_id) DO NOTHING
            SQL, [$company, $channel->channelId, $user, $reason]);
    }

    public function revoked(string $company, EntityChannel $channel, string $user): bool
    {
        return $this->database->connection('pgsql')->table('messenger.msg_entity_subscriptions')->useWritePdo()
            ->where('company_id', $company)->where('chatom_channel_id', $channel->channelId)->where('user_id', $user)
            ->where('is_revoked', true)->exists();
    }

    public function badgeRows(MessengerAccess $access): array
    {
        return $this->database->connection('pgsql')->select(<<<'SQL'
            SELECT subscription.chatom_channel_id, subscription.last_read_seq, subscription.unread_mentions_count,
                subscription.notification_level, channel.last_message_seq, channel.entity_type, channel.entity_id, channel.acl_version
            FROM messenger.msg_entity_subscriptions AS subscription
            JOIN messenger.msg_entity_channels AS channel USING (company_id, chatom_channel_id)
            WHERE subscription.company_id = ? AND subscription.user_id = ?
                AND subscription.is_following = true AND subscription.is_revoked = false AND channel.status = 'active'
            SQL, [$access->companyId, $access->actorId], useReadPdo: false);
    }
}
