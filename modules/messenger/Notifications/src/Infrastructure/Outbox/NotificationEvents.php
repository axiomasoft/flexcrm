<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Notifications\Infrastructure\Outbox;

use Closure;
use FlexChassis\Kernel\Scope\ScopeContext;
use FlexChassis\Outbox\Contracts\ConsumedDelivery;
use FlexChassis\Outbox\Contracts\ConsumerHandlerInterface;
use FlexCrm\Modules\Notifications\Application\Actions\DispatchNotificationBatchHandler;
use FlexCrm\Modules\Notifications\Application\Ports\NotificationEventStore;
use FlexCrm\Modules\Notifications\Domain\NotificationInput;
use FlexCrm\Modules\Notifications\Infrastructure\NotificationProcessScope;
use FlexCrm\Modules\Notifications\Infrastructure\Repositories\PgGroupMembersRef;
use RuntimeException;

final readonly class NotificationEvents implements ConsumerHandlerInterface
{
    private const array REVOKES = [
        'access.active_role.switched' => ['crm', 'intra_account', 'user_id'],
        'access.assignment.revoked' => ['crm', 'intra_account', 'user_id'],
        'identity.membership.revoked' => ['central', 'cross_plane', 'identity_id'],
        'org.user.deactivated' => ['crm', 'intra_account', 'user_id'],
    ];

    /** @param (Closure(ScopeContext, string, string, string): void)|null $announcementFanout */
    public function __construct(
        private NotificationProcessScope $scopes,
        private NotificationEventStore $repository,
        private DispatchNotificationBatchHandler $dispatch,
        private ?PgGroupMembersRef $groupMembers = null,
        private ?Closure $announcementFanout = null,
    ) {}

    public function consumerName(): string
    {
        return 'notifications';
    }

    public function handle(ConsumedDelivery $delivery): void
    {
        $event = $delivery->envelope;
        if ($this->handleRevocation($delivery)) {
            return;
        }
        if ($event->eventType === 'webhook.subscription.paused') {
            $scope = $this->scope($delivery, 'feed', 'intra_account');
            if (($event->payload['is_mandatory_immediate'] ?? null) !== true) {
                throw new RuntimeException('Automatic webhook pause requires mandatory notification.');
            }
            $company = NotificationInput::uuid($event->scopeId);
            $item = (object) [
                'source_event_id' => $event->eventId,
                'recipient_id' => NotificationInput::uuid($event->payload['recipient_id'] ?? null),
                'category' => 'webhook_subscription_paused',
                'is_mandatory_immediate' => true,
                'payload' => (object) ['subscription_id' => NotificationInput::uuid($event->payload['subscription_id'] ?? null)],
            ];
            $this->repository->batch($scope, fn () => $this->dispatch->handle($company, [$item]));

            return;
        }
        if (in_array($event->eventType, ['soc.group.member_joined', 'soc.group.member_left'], true)) {
            $scope = $this->scope($delivery, 'feed', 'intra_account');
            $company = NotificationInput::uuid($event->scopeId);
            $group = NotificationInput::uuid($event->payload['group_id'] ?? null);
            $user = NotificationInput::uuid($event->payload['user_id'] ?? null);
            $state = $event->eventType === 'soc.group.member_joined' ? 'active' : 'left';
            $this->groupMembers?->sync($scope, $company, $group, $user, $state, $event->revision);

            return;
        }
        if (!in_array($event->eventType, ['soc.post.published', 'soc.post.ack_reminder_due'], true)) {
            return;
        }
        $scope = $this->scope($delivery, 'feed', 'intra_account');
        $company = NotificationInput::uuid($event->scopeId);
        $post = NotificationInput::uuid($event->payload['post_id'] ?? null);
        if (($event->payload['is_mandatory_immediate'] ?? null) !== true) {
            return;
        }
        if ($event->eventType === 'soc.post.ack_reminder_due') {
            $source = NotificationInput::uuid($event->payload['source_event_id'] ?? null);
            $user = NotificationInput::uuid($event->payload['recipient_id'] ?? null);
            $this->repository->batch($scope, fn () => $this->dispatch->handle($company, [$this->ackItem($source, $user, $post)]));

            return;
        }
        if ($this->announcementFanout !== null) {
            ($this->announcementFanout)($scope, $company, $post, $event->eventId);
        }
    }

    public function handleRevocation(ConsumedDelivery $delivery): bool
    {
        $event = $delivery->envelope;
        $type = self::REVOKES[$event->eventType] ?? null;
        if ($type === null) {
            return false;
        }
        [$producer, $routing, $actorKey] = $type;
        $scope = $this->scope($delivery, $producer, $routing);
        $actor = NotificationInput::uuid($event->payload[$actorKey] ?? null);
        if (($event->payload['account_id'] ?? $scope->accountId) !== $scope->accountId
            || ($event->payload['company_id'] ?? $event->scopeId) !== $event->scopeId
            || ($event->eventType === 'access.active_role.switched' && $event->actorType === 'human' && $actor !== $event->actorId)) {
            throw new RuntimeException('Revocation subject and route do not match.');
        }
        $this->repository->clear($scope, $event->eventId, $actor, $event->scopeId);

        return true;
    }

    private function scope(ConsumedDelivery $delivery, string $producer, string $routing): ScopeContext
    {
        $scope = $this->scopes->worker();
        $event = $delivery->envelope;
        if ($event->accountId !== $scope->accountId || $event->producerCell !== $producer
            || $event->routingScope !== $routing || $event->schemaVersion !== 1 || $event->eventId !== $delivery->eventId) {
            throw new RuntimeException('Notification delivery has an invalid producer or routing envelope.');
        }

        return $scope;
    }

    private function ackItem(string $source, string $recipient, string $post): object
    {
        return (object) [
            'source_event_id' => $source, 'recipient_id' => $recipient,
            'category' => 'requires_ack', 'payload' => (object) ['post_id' => $post],
        ];
    }
}
