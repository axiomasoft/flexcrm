<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Notifications\Application\Queries;

use FlexChassis\Kernel\Problem\{DomainProblem, ProblemCategory};
use FlexCrm\Modules\Notifications\Application\Dto\{GetEntitySubscriptionInput, GetEntitySubscriptionOutput};
use FlexCrm\Modules\Notifications\Application\Ports\Notifications;
use FlexCrm\Modules\Notifications\Application\Support\NotificationsOperationScope;
use FlexCrm\Sdk\Attributes\{ExposeMcp, ExposeRest, ExposeWire, HitlPolicy, HttpMethod, IdempotencyPolicy, Operation, RequiresEntitlement, RequiresPermission};
use FlexCrm\Sdk\Operations\OperationContext;
use Ramsey\Uuid\Uuid;

#[Operation(
    id: 'notifications.subscriptions.get_entity',
    mutation: false,
    idempotency: IdempotencyPolicy::NONE,
    hitl: HitlPolicy::NONE,
    transactional: false,
    summary: 'Inspect notification subscription state for an entity discussion.',
)]
#[ExposeRest(method: HttpMethod::GET, path: '/api/v1/notifications/subscriptions/{entityType}/{entityId}')]
#[ExposeWire(path: '/internal/v1/notifications/subscriptions/get-entity', allowedCallers: ['messenger', 'ai'], mutation: false)]
#[ExposeMcp(name: 'notifications_subscriptions_get_entity_state', description: 'Read notification subscription state on an entity.', readOnlyHint: true)]
#[RequiresPermission('notifications.subscription.view')]
#[RequiresEntitlement(featureKey: 'notifications.core.enabled', appSlot: 'plan:base')]
final readonly class GetEntitySubscriptionQuery
{
    public function __construct(private ?Notifications $notifications = null) {}

    #[\NoDiscard]
    public function execute(GetEntitySubscriptionInput $input, OperationContext $ctx): GetEntitySubscriptionOutput
    {
        if (trim($input->entityType) === '' || !Uuid::isValid($input->entityId)) {
            throw new DomainProblem(ProblemCategory::Validation, 'notifications.invalid_entity_ref', 'Invalid subscription entity reference.');
        }
        if ($this->notifications === null) {
            throw new DomainProblem(ProblemCategory::Unavailable, 'notifications.store_unavailable', 'Notifications store is unavailable.');
        }

        $pref = $this->notifications->entitySubscription(NotificationsOperationScope::fromContext($ctx), $input->entityType, $input->entityId);
        $state = $pref === null ? 'unsubscribed_revoked' : ($pref->state ?? ($pref->digest_mode === 'off' ? 'subscribed_muted' : 'subscribed_manual'));

        return new GetEntitySubscriptionOutput($input->entityType, $input->entityId, $state);
    }
}
