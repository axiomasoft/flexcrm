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
use FlexCrm\Modules\Messenger\Application\Ports\MessageIndex;
use FlexCrm\Modules\Messenger\Application\Ports\AttachmentRepository;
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
        private ?MessageIndex $index = null,
        private ?AttachmentRepository $attachments = null,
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

            $page = $this->chat->history('entity_discussions', $channel->channelId, $cursor, $access->actorId);
            $refs = $this->attachments?->entityReferences($current->channelId, array_column($page['items'], 'id')) ?? [];
            foreach ($page['items'] as &$item) {
                $item['attachments'] = $refs[$item['id']] ?? [];
            }

            return $page;
        });
    }

    public function search(MessengerAccess $access, EntityReference $entity, string $query, ?string $cursor, ?string $cap, ?string $expectedChannel, bool $workspaceCompany = false): array
    {
        $access->require('comms.messenger.enabled');
        $access->require('messenger.channel.read');
        $access->require('messenger.channel.search');
        $binding = $this->binding($access, $entity) ?? throw $this->denied();
        $merged = !$workspaceCompany && $binding->isReadOnlyMerged() ? $this->authorizeMerged($access, $binding) : null;
        if ($merged === null) {
            $this->ensure->authorizeSubject($access, $entity, $binding, $cap, $workspaceCompany);
        }

        return $this->transactions->run($access->scope, function () use ($access, $entity, $binding, $merged, $query, $cursor, $expectedChannel): array {
            $current = $merged === null
                ? $this->ensure->authorizedChannel($access, $entity, $binding->aclVersion)
                : $this->currentMerged($access, $entity, $merged);
            $this->assertChannel($current, $expectedChannel);

            return $this->chat->search('entity_discussions', $current->channelId, $access->actorId, $query, $cursor);
        });
    }

    public function edit(MessengerAccess $access, EntityReference $entity, string $message, string $body, int $revision, ?string $cap, ?string $expectedChannel, bool $workspaceCompany = false): array
    {
        $access->require('messenger.message.edit');

        return $this->mutateMessage($access, $entity, $cap, $expectedChannel, $workspaceCompany,
            fn (EntityChannel $binding): array => $this->chat->edit('entity_discussions', $binding->channelId, $access->actorId, $message, $body, $revision));
    }

    public function remove(MessengerAccess $access, EntityReference $entity, string $message, int $revision, ?string $cap, ?string $expectedChannel, bool $workspaceCompany = false): void
    {
        $access->require('messenger.message.delete');
        $this->mutateMessage($access, $entity, $cap, $expectedChannel, $workspaceCompany,
            function (EntityChannel $binding) use ($access, $message, $revision): void {
                $this->chat->remove('entity_discussions', $binding->channelId, $access->actorId, $message, $revision);
            });
    }

    public function setReaction(MessengerAccess $access, EntityReference $entity, string $message, string $emoji, bool $present, string $operationId,
        ?string $cap, ?string $expectedChannel, bool $workspaceCompany = false): array
    {
        $access->require('messenger.message.react');
        return $this->mutateMessage($access, $entity, $cap, $expectedChannel, $workspaceCompany,
            function (EntityChannel $binding) use ($access, $message, $emoji, $present, $operationId): array {
                $current = $this->chat->message('entity_discussions', $binding->channelId, $access->actorId, $message);
                $index = $this->index ?? throw $this->denied();
                return $index->reserveReaction($access, 'entity_discussions', $binding->channelId, $message, $emoji, $present, $operationId)
                    ? $this->chat->setReaction('entity_discussions', $binding->channelId, $access->actorId, $message, $emoji, $present) : $current;
            });
    }

    /** The owner authorizes outside the transaction; the current local ACL fence guards the mutation. */
    private function mutateMessage(MessengerAccess $access, EntityReference $entity, ?string $cap, ?string $expectedChannel, bool $workspaceCompany, \Closure $mutation): mixed
    {
        $access->require('comms.messenger.enabled');
        $access->require('messenger.channel.read');
        $binding = $this->binding($access, $entity) ?? throw $this->denied();
        $this->ensure->authorizeSubject($access, $entity, $binding, $cap, $workspaceCompany);

        return $this->transactions->run($access->scope, function () use ($access, $entity, $binding, $expectedChannel, $mutation): mixed {
            $this->channels->lockProvisioning($access->companyId, $entity);
            $current = $this->ensure->authorizedChannel($access, $entity, $binding->aclVersion);
            if ($current->isReadOnlyMerged()) {
                throw $this->denied();
            }
            $this->assertChannel($current, $expectedChannel);
            $state = $this->discussions->entityState($current->channelId, $access->companyId, $access->actorId);
            if ($state === null || $state->frozen || $state->archived_at !== null || $state->locked_at !== null) {
                throw $this->denied();
            }
            return $mutation($current);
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

            $capabilities = $write ? ['read', 'send'] : ['read'];
            if (in_array('messenger.channel.search', $access->capabilities, true)) {
                $capabilities[] = 'search';
            }
            if ($authorized === null && !$state->frozen && $state->archived_at === null && $state->locked_at === null) {
                foreach (['edit' => 'messenger.message.edit', 'delete' => 'messenger.message.delete', 'reaction_state' => 'messenger.message.react'] as $action => $permission) {
                    if (in_array($permission, $access->capabilities, true)) {
                        $capabilities[] = $action;
                    }
                }
            }
            return [
                'space' => 'entity_discussions', 'channelId' => $current->channelId, 'mode' => $write ? 'write' : 'readonly',
                'capabilities' => $capabilities, 'accessEpoch' => $current->aclVersion,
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

            return $this->chat->history('entity_discussions', $current->channelId, $cursor, $access->actorId);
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

    public function attachmentGate(MessengerAccess $access, EntityReference $entity, ?string $cap, ?string $expectedChannel,
        bool $workspaceCompany, bool $write, \Closure $work): mixed
    {
        $access->require('comms.messenger.enabled');
        $access->require('messenger.channel.read');
        if ($write) {
            if ($workspaceCompany) {
                $access->require('messenger.message.post_internal');
            }

            return $this->mutateMessage($access, $entity, $cap, $expectedChannel, $workspaceCompany,
                static fn (EntityChannel $binding) => $work($binding->channelId, $binding->aclVersion));
        }
        $binding = $this->binding($access, $entity) ?? throw $this->denied();
        $decision = $this->ensure->authorizeSubject($access, $entity, $binding, $cap, $workspaceCompany);
        if (!$decision->allowed || $decision->archived === true) {
            throw $this->denied();
        }

        return $this->transactions->run($access->scope, function () use ($access, $entity, $binding, $expectedChannel, $work) {
            $current = $this->ensure->authorizedChannel($access, $entity, $binding->aclVersion);
            $current->requireActive();
            $this->assertChannel($current, $expectedChannel ?? $binding->channelId);

            return $work($current->channelId, $current->aclVersion);
        });
    }
}
