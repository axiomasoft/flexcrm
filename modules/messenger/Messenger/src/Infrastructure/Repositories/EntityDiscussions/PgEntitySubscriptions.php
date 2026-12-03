<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Messenger\Infrastructure\Repositories\EntityDiscussions;

use FlexCrm\Modules\Messenger\Application\Ports\EntityDiscussions\EntitySubscriptions;
use FlexCrm\Modules\Messenger\Domain\Entities\DiscussionBindingState;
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
        // A non-active binding (suspended or revoked) is never reactivated by a subscription.
        $this->database->connection('pgsql')->statement(<<<'SQL'
            INSERT INTO messenger.msg_entity_subscriptions (company_id, chatom_channel_id, user_id, subscription_reason)
            VALUES (?, ?, ?, ?)
            ON CONFLICT (company_id, chatom_channel_id, user_id) DO NOTHING
            SQL, [$company, $channel->channelId, $user, $reason]);
    }

    public function bindingState(string $company, EntityChannel $channel, string $user): ?DiscussionBindingState
    {
        return $this->binding($company, $channel, $user)['state'] ?? null;
    }

    public function binding(string $company, EntityChannel $channel, string $user): ?array
    {
        $row = $this->database->connection('pgsql')->table('messenger.msg_entity_subscriptions')->useWritePdo()
            ->where('company_id', $company)->where('chatom_channel_id', $channel->channelId)->where('user_id', $user)
            ->first(['binding_state', 'last_acl_version']);
        if ($row === null) {
            return null;
        }

        return [
            'state' => DiscussionBindingState::from((string) $row->binding_state),
            'last_acl_version' => (int) $row->last_acl_version,
        ];
    }

    public function transitionBinding(
        string $company,
        EntityChannel $channel,
        string $user,
        DiscussionBindingState $from,
        DiscussionBindingState $to,
        int $aclVersion,
    ): bool {
        return $this->database->connection('pgsql')->affectingStatement(<<<'SQL'
            UPDATE messenger.msg_entity_subscriptions
               SET binding_state = ?,
                   last_acl_version = GREATEST(last_acl_version, ?),
                   is_following = CASE WHEN ?::text = 'revoked' THEN false ELSE is_following END
             WHERE company_id = ? AND chatom_channel_id = ? AND user_id = ?
               AND binding_state = ? AND last_acl_version <= ?
            SQL, [$to->value, $aclVersion, $to->value, $company, $channel->channelId, $user, $from->value, $aclVersion]) === 1;
    }

    public function badgeRows(MessengerAccess $access): array
    {
        return $this->database->connection('pgsql')->select(<<<'SQL'
            SELECT subscription.chatom_channel_id, subscription.last_read_seq, subscription.unread_mentions_count,
                subscription.notification_level, channel.last_message_seq, channel.entity_type, channel.entity_id, channel.acl_version
            FROM messenger.msg_entity_subscriptions AS subscription
            JOIN messenger.msg_entity_channels AS channel USING (company_id, chatom_channel_id)
            WHERE subscription.company_id = ? AND subscription.user_id = ?
                AND subscription.is_following = true AND subscription.binding_state = 'active' AND channel.status = 'active'
            SQL, [$access->companyId, $access->actorId], useReadPdo: false);
    }
}
