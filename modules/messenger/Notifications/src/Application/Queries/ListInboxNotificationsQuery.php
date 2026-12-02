<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Notifications\Application\Queries;

use FlexChassis\Kernel\Problem\{DomainProblem, ProblemCategory};
use FlexCrm\Modules\Notifications\Application\Dto\{InboxNotificationItemDto, ListInboxNotificationsInput, ListInboxNotificationsOutput};
use FlexCrm\Modules\Notifications\Application\Ports\Notifications;
use FlexCrm\Modules\Notifications\Application\Support\NotificationsOperationScope;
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
#[ExposeMcp(name: 'notifications_inbox_list', description: 'List notifications in the current user inbox.', readOnlyHint: true)]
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

        $page = $this->notifications->inbox(
            NotificationsOperationScope::fromContext($ctx),
            $input->beforeId,
            $input->unreadOnly,
        );
        $rawItems = array_slice($page['items'] ?? [], 0, $input->limit);
        $items = array_map(
            static function (object|array $row): InboxNotificationItemDto {
                $r = (array) $row;

                return new InboxNotificationItemDto(
                    (string) ($r['id'] ?? ''),
                    (string) ($r['category'] ?? ''),
                    (string) ($r['urgency'] ?? 'direct_action'),
                    (bool) ($r['is_mandatory_immediate'] ?? false),
                    (int) ($r['item_count'] ?? 1),
                    isset($r['read_at']) ? (string) $r['read_at'] : null,
                    (string) ($r['created_at'] ?? ''),
                );
            },
            $rawItems,
        );

        return new ListInboxNotificationsOutput(array_values($items), $page['next_cursor'] ?? null);
    }
}
