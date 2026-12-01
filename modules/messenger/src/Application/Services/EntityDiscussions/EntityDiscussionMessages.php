<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Messenger\Application\Services\EntityDiscussions;

use FlexCrm\Modules\Messenger\Application\Actions\EntityDiscussions\EnsureEntityChannelHandler;
use FlexCrm\Modules\Messenger\Application\Ports\EntityDiscussions\EntityChannelRepository;
use FlexCrm\Modules\Messenger\Application\Ports\EntityDiscussions\EntityDiscussionEvents;
use FlexCrm\Modules\Messenger\Application\Ports\MessengerTransaction;
use FlexCrm\Modules\Messenger\Application\Ports\EntityDiscussions\MentionFanOutQueue;
use FlexCrm\Modules\Messenger\Application\Ports\SpaceChatGateway;
use FlexCrm\Modules\Messenger\Domain\EntityDiscussions\EntityReference;
use FlexCrm\Modules\Messenger\Domain\MessengerAccess;

final readonly class EntityDiscussionMessages
{
    public function __construct(
        private EnsureEntityChannelHandler $ensure,
        private MessengerTransaction $transactions,
        private EntityChannelRepository $channels,
        private SpaceChatGateway $chat,
        private MentionFanOutQueue $mentions,
        private EntityDiscussionEvents $events,
    ) {}

    public function list(MessengerAccess $access, EntityReference $entity, ?string $cursor, ?string $cap): array
    {
        $channel = $this->ensure->handle($access, $entity, $cap);

        return $this->transactions->run($access->scope, function () use ($access, $entity, $channel, $cursor): array {
            $this->ensure->authorizedChannel($access, $entity, $channel->aclVersion);

            return $this->chat->history('entity_discussions', $channel->channelId, $cursor);
        });
    }

    public function send(MessengerAccess $access, EntityReference $entity, string $body, string $clientId, ?string $cap): array
    {
        $channel = $this->ensure->handle($access, $entity, $cap);

        $message = $this->transactions->run($access->scope, function () use ($access, $entity, $channel, $body, $clientId): array {
            // Serialize sequence updates with other senders before taking the shared version fence.
            $this->channels->lockProvisioning($access->companyId, $entity);
            $this->ensure->authorizedChannel($access, $entity, $channel->aclVersion);
            $message = $this->chat->sendToSpace('entity_discussions', $access->actorId, $channel->channelId, $body, $clientId);
            if ($this->channels->recordMessage($access->companyId, $entity, $channel, $message)) {
                $this->events->enqueue($access, 'comms.message.posted', 'entity-messages:'.$channel->channelId, $message['position'], [
                    'space_key' => 'entity_discussions', 'channel_id' => $channel->channelId,
                    'message_id' => $message['id'], 'acl_version' => $channel->aclVersion,
                ]);
            }

            return $message;
        });
        $this->mentions->dispatch($access, $entity, $channel->aclVersion, $message);

        return $message;
    }
}
