<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Notifications\Application\Actions;

use FlexChassis\Kernel\Problem\{DomainProblem, ProblemCategory};
use FlexCrm\Modules\Notifications\Application\Dto\{DispatchNotificationBatchInput, DispatchNotificationBatchOutput};
use FlexCrm\Sdk\Attributes\{ExposeWire, HitlPolicy, IdempotencyPolicy, Operation, RequiresEntitlement, RequiresPermission};
use FlexCrm\Sdk\Operations\OperationContext;

#[Operation(
    id: 'notifications.deliveries.dispatch_batch',
    mutation: true,
    idempotency: IdempotencyPolicy::REQUIRED_JCS_24H,
    hitl: HitlPolicy::NONE,
    summary: 'Dispatch up to 50 idempotent notification deliveries from another macro-cell.',
)]
#[ExposeWire(path: '/internal/v1/notifications/deliveries/dispatch-batch', allowedCallers: ['crm', 'files', 'feed', 'central'])]
#[RequiresPermission('wire.notifications.dispatch')]
#[RequiresEntitlement(appSlot: 'plan:base')]
final readonly class DispatchNotificationBatchAction
{
    public function __construct(private ?DispatchNotificationBatchHandler $handler = null) {}

    #[\NoDiscard]
    public function execute(DispatchNotificationBatchInput $input, OperationContext $ctx): DispatchNotificationBatchOutput
    {
        if (count($input->items) > 50) {
            throw new DomainProblem(ProblemCategory::Validation, 'notifications.batch_too_large', 'Notification batch accepts at most 50 items.');
        }
        if ($this->handler === null) {
            throw new DomainProblem(ProblemCategory::Unavailable, 'notifications.dispatch_unavailable', 'Notification batch handler is unavailable.');
        }

        return new DispatchNotificationBatchOutput(0);
    }
}
