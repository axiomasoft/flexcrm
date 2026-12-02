<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Notifications\Application\Actions;

use FlexChassis\Kernel\Problem\{DomainProblem, ProblemCategory};
use FlexCrm\Modules\Notifications\Application\Dto\{UpdateEntityMuteInput, UpdateEntityMuteOutput};
use FlexCrm\Modules\Notifications\Application\Ports\Notifications;
use FlexCrm\Modules\Notifications\Application\Support\NotificationsOperationScope;
use FlexCrm\Sdk\Attributes\{ExposeMcp, ExposeRest, ExposeWire, HitlPolicy, HttpMethod, IdempotencyPolicy, Operation, RequiresEntitlement, RequiresPermission};
use FlexCrm\Sdk\Operations\OperationContext;
use Ramsey\Uuid\Uuid;

#[Operation(
    id: 'notifications.subscriptions.update_mute',
    mutation: true,
    idempotency: IdempotencyPolicy::REQUIRED_JCS_24H,
    hitl: HitlPolicy::OPTIONAL_ELICITATION,
    summary: 'Update 4-state entity notification subscription (manual, participant, muted, revoked).',
)]
#[ExposeRest(method: HttpMethod::PATCH, path: '/api/v1/notifications/subscriptions/{entityType}/{entityId}/mute')]
#[ExposeWire(path: '/internal/v1/notifications/subscriptions/update-mute', allowedCallers: ['messenger', 'ai'])]
#[ExposeMcp(name: 'notifications_subscriptions_update_entity_mute', description: 'Mute, unmute or unsubscribe from an entity discussion.', idempotentHint: true)]
#[RequiresPermission('notifications.subscription.manage')]
#[RequiresEntitlement(featureKey: 'notifications.core.enabled', appSlot: 'plan:base')]
final readonly class UpdateEntityMuteAction
{
    public const array ALLOWED_STATES = [
        'subscribed_manual',
        'subscribed_participant',
        'subscribed_muted',
        'unsubscribed_revoked',
    ];

    public function __construct(private ?Notifications $notifications = null) {}

    #[\NoDiscard]
    public function execute(UpdateEntityMuteInput $input, OperationContext $ctx): UpdateEntityMuteOutput
    {
        if (trim($input->entityType) === '' || !Uuid::isValid($input->entityId)
            || !in_array($input->subscriptionState, self::ALLOWED_STATES, true)) {
            throw new DomainProblem(ProblemCategory::Validation, 'notifications.invalid_subscription_state', 'Invalid entity subscription state.');
        }
        if ($this->notifications === null) {
            throw new DomainProblem(ProblemCategory::Unavailable, 'notifications.store_unavailable', 'Notifications store is unavailable.');
        }

        $scope = NotificationsOperationScope::fromContext($ctx);
        $digestMode = match ($input->subscriptionState) {
            'subscribed_muted', 'unsubscribed_revoked' => 'off',
            default => 'instant',
        };
        $this->notifications->savePreference(
            $scope,
            'sub_'.substr(hash('sha256', $input->entityType.':'.$input->entityId), 0, 32),
            $digestMode,
            ['state' => $input->subscriptionState, 'entity_type' => $input->entityType, 'entity_id' => $input->entityId],
        );

        return new UpdateEntityMuteOutput($input->entityType, $input->entityId, $input->subscriptionState);
    }
}
