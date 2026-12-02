<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Notifications\Application\Queries;

use FlexChassis\Kernel\Problem\{DomainProblem, ProblemCategory};
use FlexCrm\Modules\Notifications\Application\Dto\{ListInboxNotificationsInput, ListInboxNotificationsOutput};
use FlexCrm\Modules\Notifications\Application\Ports\Notifications;
use FlexCrm\Sdk\Attributes\{ExposeMcp, ExposeRest, ExposeWire, HitlPolicy, HttpMethod, IdempotencyPolicy, Operation, RequiresEntitlement, RequiresPermission};
use FlexCrm\Sdk\Operations\OperationContext;

#[Operation(
    id: 'notifications.inbox.list',
    mutation: false,
    idempotency: IdempotencyPolicy::NONE,
    hitl: HitlPolicy::NONE,
    transactional: false,
    summary: 'List inbox notifications for the current actor.',
)]
#[ExposeRest(method: HttpMethod::GET, path: '/api/v1/notifications/inbox')]
#[ExposeWire(path: '/internal/v1/notifications/inbox/list', allowedCallers: ['messenger', 'ai'], mutation: false)]
#[ExposeMcp(name: 'notifications_list_inbox', description: 'List notifications in the current user inbox.', readOnlyHint: true)]
#[RequiresPermission('notifications.inbox.view')]
#[RequiresEntitlement(featureKey: 'notifications.core.enabled', appSlot: 'plan:base')]
final readonly class ListInboxNotificationsQuery
{
    public function __construct(private ?Notifications $notifications = null) {}

    #[\NoDiscard]
    public function execute(ListInboxNotificationsInput $input, OperationContext $ctx): ListInboxNotificationsOutput
    {
        if ($input->limit < 1 || $input->limit > 100) {
            throw new DomainProblem(ProblemCategory::Validation, 'notifications.invalid_limit', 'Inbox limit must be between 1 and 100.');
        }
        if ($this->notifications === null) {
            throw new DomainProblem(ProblemCategory::Unavailable, 'notifications.store_unavailable', 'Notifications store is unavailable.');
        }

        return new ListInboxNotificationsOutput([], null);
    }
}
