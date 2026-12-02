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

        $key = 'sub_'.substr(hash('sha256', $input->entityType.':'.$input->entityId), 0, 32);
        $state = 'unsubscribed_revoked';
        foreach ($this->notifications->preferences(NotificationsOperationScope::fromContext($ctx)) as $pref) {
            $p = (array) $pref;
            if (($p['category'] ?? null) === $key) {
                $quiet = is_array($p['quiet_hours_json'] ?? null) ? $p['quiet_hours_json'] : [];
                $state = is_string($quiet['state'] ?? null) ? $quiet['state'] : (($p['digest_mode'] ?? 'off') === 'off' ? 'subscribed_muted' : 'subscribed_manual');
                break;
            }
        }

        return new GetEntitySubscriptionOutput($input->entityType, $input->entityId, $state);
    }
}
