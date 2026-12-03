<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Messenger\Application\Services\EntityDiscussions;

use FlexCrm\Modules\Messenger\Application\Actions\EntityDiscussions\EnsureEntityChannelHandler;
use FlexCrm\Modules\Messenger\Application\Services\EntityDiscussionSyncService;
use FlexChassis\Kernel\Problem\{DomainProblem, ProblemCategory};
use FlexCrm\Modules\Messenger\Application\Ports\EntityDiscussions\EntityChannelRepository;
use FlexCrm\Modules\Messenger\Application\Ports\EntityDiscussions\EntityDiscussionEvents;
use FlexCrm\Modules\Messenger\Application\Ports\MessengerTransaction;
use FlexCrm\Modules\Messenger\Application\Ports\EntityDiscussions\MentionFanOutQueue;
use FlexCrm\Modules\Messenger\Application\Ports\SpaceChatGateway;
use FlexCrm\Modules\Messenger\Domain\EntityDiscussions\EntityChannel;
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
        private ?EntityDiscussionSyncService $sync = null,
    ) {}

    public function list(MessengerAccess $access, EntityReference $entity, ?string $cursor, ?string $cap): array
    {
        $existing = $this->transactions->run($access->scope, fn () => $this->channels->find($access->companyId, $entity));
        if ($existing !== null && $existing->isReadOnlyMerged()) {
            return $this->mergedHistory($access, $entity, $existing, $cursor);
        }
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

    /**
     * CF-15: the history of a `read_only_merged` source channel stays in place and is readable only when the merge
     * TARGET is visible (EntityAuthority resolve_access_batch, outside the transaction). Writes stay forbidden.
     */
    private function mergedHistory(MessengerAccess $access, EntityReference $entity, EntityChannel $channel, ?string $cursor): array
    {
        if ($this->sync === null) {
            throw new DomainProblem(ProblemCategory::Authorization, 'messenger.entity_access_denied', 'Entity discussion access denied.');
        }
        $authorized = $this->sync->authorizeMergedHistory($access, $channel);

        return $this->transactions->run($access->scope, function () use ($access, $entity, $authorized, $cursor): array {
            $current = $this->channels->find($access->companyId, $entity, lockForShare: true);
            if ($current === null || !$current->isReadOnlyMerged() || $current->mergedInto() !== $authorized->mergedInto()) {
                throw new DomainProblem(ProblemCategory::Authorization, 'messenger.entity_access_denied', 'Entity discussion access denied.');
            }

            return $this->chat->history('entity_discussions', $current->channelId, $cursor);
        });
    }
}
