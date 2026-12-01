<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Messenger\Infrastructure\Repositories\EntityDiscussions;

use FlexChassis\Runtime\ConnectionHygiene;
use FlexCrm\Modules\Messenger\Application\Ports\EntityDiscussions\MentionNotifications;
use FlexCrm\Modules\Messenger\Domain\MessengerAccess;
use Illuminate\Contracts\Broadcasting\Factory as BroadcastFactory;
use Illuminate\Contracts\Cache\Factory as CacheFactory;
use Throwable;

final readonly class RedisMentionNotifications implements MentionNotifications
{
    public function __construct(
        private BroadcastFactory $broadcast,
        private CacheFactory $cache,
        private ConnectionHygiene $hygiene,
    ) {}

    public function notify(MessengerAccess $author, string $recipient, string $messageId, string $event): void
    {
        $this->hygiene->assertIdle();
        $account = str_replace('-', '', $author->scope->accountId);
        $key = "comms:mention:{$account}:{$messageId}:{$recipient}:{$event}";
        if (!$this->cache->store('central')->add($key, true, 86400)) {
            return;
        }
        try {
            // The author warning and the target notice carry no discussion content or recipient list.
            $this->broadcast->connection()->broadcast(["private-acc.{$account}.user.{$recipient}"], $event, ['message_id' => $messageId]);
        } catch (Throwable $failure) {
            $this->cache->store('central')->forget($key);
            throw $failure;
        }
    }
}
