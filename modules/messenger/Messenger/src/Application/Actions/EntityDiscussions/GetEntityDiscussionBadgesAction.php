<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Messenger\Application\Actions\EntityDiscussions;

use FlexChassis\Runtime\ConnectionHygiene;
use FlexCrm\Modules\Messenger\Application\Ports\EntityDiscussions\EntityAclAuthority;
use FlexCrm\Modules\Messenger\Application\Ports\EntityDiscussions\EntityAclCache;
use FlexCrm\Modules\Messenger\Application\Ports\EntityDiscussions\EntitySubscriptions;
use FlexCrm\Modules\Messenger\Application\Ports\MessengerTransaction;
use FlexCrm\Modules\Messenger\Domain\EntityDiscussions\EntityReference;
use FlexCrm\Modules\Messenger\Domain\MessengerAccess;

final readonly class GetEntityDiscussionBadgesAction
{
    public function __construct(
        private ConnectionHygiene $hygiene,
        private MessengerTransaction $transactions,
        private EntitySubscriptions $subscriptions,
        private EntityAclAuthority $authority,
        private EntityAclCache $cache,
    ) {}

    public function handle(MessengerAccess $access): array
    {
        $this->hygiene->assertIdle();
        $epoch = $this->cache->userEpoch($access);
        $rows = $this->rows($access);
        $visible = $this->cache->visibleChannels($access);
        $unknown = [];
        foreach ($rows as $row) {
            $entity = new EntityReference($row->entity_type, $row->entity_id);
            if (($visible[$row->chatom_channel_id] ?? null) !== (int) $row->acl_version) {
                unset($visible[$row->chatom_channel_id]);
                $unknown[] = $entity;
            }
        }

        $decisions = $unknown === [] ? [] : $this->authority->checkBatch($access, $unknown);
        $versions = [];
        foreach ($rows as $row) {
            if (isset($visible[$row->chatom_channel_id]) || ($decisions[$row->entity_type.':'.$row->entity_id] ?? false) === true) {
                $versions[$row->chatom_channel_id] = (int) $row->acl_version;
            }
        }

        $badges = [];
        $cached = [];
        foreach ($this->rows($access) as $row) {
            if (($versions[$row->chatom_channel_id] ?? null) === (int) $row->acl_version) {
                $cached[$row->chatom_channel_id] = (int) $row->acl_version;
                $badges[] = [
                    'channel_id' => $row->chatom_channel_id,
                    'unread' => max(0, (int) $row->last_message_seq - (int) $row->last_read_seq),
                    'unread_mentions' => (int) $row->unread_mentions_count, 'notification_level' => $row->notification_level,
                ];
            }
        }
        if ($epoch !== $this->cache->userEpoch($access)) {
            return [];
        }
        if ($epoch !== null) {
            $this->cache->storeVisibleChannels($access, $epoch, $cached);
        }

        return $badges;
    }

    private function rows(MessengerAccess $access): array
    {
        return $this->transactions->run($access->scope, fn () => $this->subscriptions->badgeRows($access));
    }
}
