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
use FlexCrm\Modules\Messenger\Infrastructure\Repositories\PgMemberlessChat;
use FlexCrm\Modules\Messenger\Infrastructure\Repositories\ResolveDiscussionRepository;

final readonly class EntityDiscussionMessages
{
    public function __construct(
        private EnsureEntityChannelHandler $ensure,
        private MessengerTransaction $transactions,
        private EntityChannelRepository $channels,
        private SpaceChatGateway $chat,
        private MentionFanOutQueue $mentions,
        private EntityDiscussionEvents $events,
        private EntityDiscussionSyncService $sync,
        private ResolveDiscussionRepository $discussions,
    ) {}

    public function list(MessengerAccess $access, EntityReference $entity, ?string $cursor, ?string $cap, ?string $expectedChannel = null, bool $workspaceCompany = false): array
    {
        $existing = $this->transactions->run($access->scope, fn () => $this->channels->find($access->companyId, $entity));
        if (!$workspaceCompany && $existing !== null && $existing->isReadOnlyMerged()) {
            $this->assertChannel($existing, $expectedChannel);

            return $this->mergedHistory($access, $entity, $existing, $cursor);
        }
        $channel = $this->ensure->handle($access, $entity, $cap, $workspaceCompany);

        return $this->transactions->run($access->scope, function () use ($access, $entity, $channel, $cursor, $expectedChannel): array {
            $current = $this->ensure->authorizedChannel($access, $entity, $channel->aclVersion);
            $this->assertChannel($current, $expectedChannel);

            return $this->chat->history('entity_discussions', $channel->channelId, $cursor);
        });
    }

    public function send(MessengerAccess $access, EntityReference $entity, string $body, string $clientId, ?string $cap, ?string $expectedChannel = null, ?string $replyTo = null, bool $workspaceCompany = false): array
    {
        if ($workspaceCompany) {
            $access->require('messenger.message.post_internal');
        }
        $channel = $this->ensure->handle($access, $entity, $cap, $workspaceCompany);

        $message = $this->transactions->run($access->scope, function () use ($access, $entity, $channel, $body, $clientId, $expectedChannel, $replyTo): array {
            // Serialize sequence updates with other senders before taking the shared version fence.
            $this->channels->lockProvisioning($access->companyId, $entity);
            $current = $this->ensure->authorizedChannel($access, $entity, $channel->aclVersion);
            $this->assertChannel($current, $expectedChannel);
            if ($replyTo !== null && !$this->chat instanceof PgMemberlessChat) {
                throw new DomainProblem(ProblemCategory::Unavailable, 'messenger.reply_unavailable', 'Message reply unavailable.');
            }
            $message = $replyTo === null
                ? $this->chat->sendToSpace('entity_discussions', $access->actorId, $channel->channelId, $body, $clientId)
                : $this->chat->sendToSpace('entity_discussions', $access->actorId, $channel->channelId, $body, $clientId, replyTo: $replyTo);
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

    public function resolve(MessengerAccess $access, EntityReference $entity, ?string $cap, bool $workspaceCompany = false): array
    {
        $binding = $this->binding($access, $entity);
        $authorized = !$workspaceCompany && $binding?->isReadOnlyMerged() ? $this->authorizeMerged($access, $binding) : null;
        $binding = $authorized ?? $this->ensure->handle($access, $entity, $cap, $workspaceCompany);

        return $this->transactions->run($access->scope, function () use ($access, $entity, $binding, $authorized): array {
            $current = $authorized === null
                ? $this->ensure->authorizedChannel($access, $entity, $binding->aclVersion)
                : $this->currentMerged($access, $entity, $authorized);
            $state = $this->discussions->entityState($current->channelId, $access->companyId, $access->actorId)
                ?? throw $this->denied();
            $write = $authorized === null && !$state->frozen && $state->archived_at === null && $state->locked_at === null
                && in_array('messenger.message.post_internal', $access->capabilities, true);

            return [
                'space' => 'entity_discussions', 'channelId' => $current->channelId, 'mode' => $write ? 'write' : 'readonly',
                'capabilities' => $write ? ['read', 'send'] : ['read'], 'accessEpoch' => $current->aclVersion,
                'lastReadMessageId' => $state->last_read_message_id,
            ];
        });
    }

    public function ownSendOutcome(MessengerAccess $access, EntityReference $entity, string $key, ?string $cap, ?string $expectedChannel, bool $workspaceCompany = false): ?array
    {
        $access->require('comms.messenger.enabled');
        $binding = $this->binding($access, $entity);
        if ($binding === null) {
            return null;
        }

        // A lookup is read-only. It must not provision a channel on an unrecognized key.
        $authorized = !$workspaceCompany && $binding->isReadOnlyMerged() ? $this->authorizeMerged($access, $binding) : null;
        if ($authorized === null) {
            $this->ensure->authorizeSubject($access, $entity, $binding, $cap, $workspaceCompany);
        }

        return $this->transactions->run($access->scope, function () use ($access, $entity, $binding, $authorized, $key, $expectedChannel): ?array {
            $current = $authorized === null
                ? $this->ensure->authorizedChannel($access, $entity, $binding->aclVersion)
                : $this->currentMerged($access, $entity, $authorized);
            $this->assertChannel($current, $expectedChannel);

            return $this->discussions->ownMessage('entity_discussions', $current->channelId, $access->actorId, $key);
        });
    }

    public function markRead(MessengerAccess $access, EntityReference $entity, string $message, ?string $cap, ?string $expectedChannel, bool $workspaceCompany = false): void
    {
        $access->require('comms.messenger.enabled');
        $binding = $this->binding($access, $entity) ?? throw $this->denied();
        $this->ensure->authorizeSubject($access, $entity, $binding, $cap, $workspaceCompany);

        $this->transactions->run($access->scope, function () use ($access, $entity, $binding, $message, $expectedChannel): void {
            $current = $this->ensure->authorizedChannel($access, $entity, $binding->aclVersion);
            $this->assertChannel($current, $expectedChannel);
            if (!$this->discussions->markDiscussionRead($access->companyId, $current->channelId, $access->actorId, $message, $current->aclVersion)) {
                throw new DomainProblem(ProblemCategory::NotFound, 'messenger.message_not_found', 'Message not found.');
            }
        });
    }

    private function binding(MessengerAccess $access, EntityReference $entity): ?EntityChannel
    {
        return $this->transactions->run($access->scope, fn () => $this->channels->find($access->companyId, $entity));
    }

    private function assertChannel(EntityChannel $binding, ?string $expected): void
    {
        if ($expected !== null && $binding->channelId !== $expected) {
            throw $this->denied();
        }
    }

    private function denied(): DomainProblem
    {
        return new DomainProblem(ProblemCategory::Authorization, 'messenger.entity_access_denied', 'Entity discussion access denied.');
    }

    /**
     * CF-15: the history of a `read_only_merged` source channel stays in place and is readable only when the merge
     * TARGET is visible (EntityAuthority resolve_access_batch, outside the transaction). Writes stay forbidden.
     */
    private function mergedHistory(MessengerAccess $access, EntityReference $entity, EntityChannel $channel, ?string $cursor): array
    {
        $authorized = $this->authorizeMerged($access, $channel);

        return $this->transactions->run($access->scope, function () use ($access, $entity, $authorized, $cursor): array {
            $current = $this->currentMerged($access, $entity, $authorized);

            return $this->chat->history('entity_discussions', $current->channelId, $cursor);
        });
    }

    private function authorizeMerged(MessengerAccess $access, EntityChannel $channel): EntityChannel
    {
        return $this->sync->authorizeMergedHistory($access, $channel);
    }

    private function currentMerged(MessengerAccess $access, EntityReference $entity, EntityChannel $authorized): EntityChannel
    {
        $current = $this->channels->find($access->companyId, $entity, lockForShare: true);
        if ($current === null || !$current->isReadOnlyMerged() || $current->mergedInto() !== $authorized->mergedInto()
            || $current->channelId !== $authorized->channelId || $current->aclVersion !== $authorized->aclVersion) {
            throw $this->denied();
        }

        return $current;
    }
}
