<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Notifications\Application\Actions;

use FlexChassis\Kernel\Problem\{DomainProblem, ProblemCategory};
use FlexCrm\Modules\Notifications\Application\Dto\{MarkNotificationsReadInput, MarkNotificationsReadOutput};
use FlexCrm\Modules\Notifications\Application\Ports\Notifications;
use FlexCrm\Modules\Notifications\Application\Support\NotificationsOperationScope;
use FlexCrm\Sdk\Attributes\{ExposeMcp, ExposeRest, ExposeWire, HitlPolicy, HttpMethod, IdempotencyPolicy, Operation, RequiresEntitlement, RequiresPermission};
use FlexCrm\Sdk\Operations\OperationContext;
use Ramsey\Uuid\Uuid;

#[Operation(
    id: 'notifications.inbox.mark_read',
    mutation: true,
    idempotency: IdempotencyPolicy::REQUIRED_JCS_24H,
    hitl: HitlPolicy::OPTIONAL_ELICITATION,
    summary: 'Mark one or all inbox notifications as read for the current actor.',
)]
#[ExposeRest(method: HttpMethod::POST, path: '/api/v1/notifications/inbox/mark-read')]
#[ExposeWire(path: '/internal/v1/notifications/inbox/mark-read', allowedCallers: ['messenger', 'ai'])]
#[ExposeMcp(name: 'notifications_inbox_mark_read', description: 'Mark one notification or all inbox notifications as read.', idempotentHint: true)]
#[RequiresPermission('notifications.inbox.manage')]
#[RequiresEntitlement(featureKey: 'notifications.core.enabled', appSlot: 'plan:base')]
final readonly class MarkNotificationsReadAction
{
    public function __construct(private ?Notifications $notifications = null) {}

    #[\NoDiscard]
    public function execute(MarkNotificationsReadInput $input, OperationContext $ctx): MarkNotificationsReadOutput
    {
        if ($input->notificationId !== null && !Uuid::isValid($input->notificationId)) {
            throw new DomainProblem(ProblemCategory::Validation, 'notifications.invalid_notification_id', 'Notification ID must be a valid UUID.');
        }
        if ($this->notifications === null) {
            throw new DomainProblem(ProblemCategory::Unavailable, 'notifications.store_unavailable', 'Notifications store is unavailable.');
        }

        $marked = $this->notifications->markRead(
            NotificationsOperationScope::fromContext($ctx),
            $input->notificationId,
        );

        return new MarkNotificationsReadOutput($marked);
    }
}
