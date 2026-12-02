<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Notifications\Application\Actions;

use FlexChassis\Kernel\Problem\{DomainProblem, ProblemCategory};
use FlexCrm\Modules\Notifications\Application\Dto\{DispatchNotificationBatchInput, DispatchNotificationBatchOutput};
use FlexCrm\Sdk\Attributes\{ExposeWire, HitlPolicy, IdempotencyPolicy, Operation, RequiresEntitlement, RequiresPermission};
use FlexCrm\Sdk\Operations\OperationContext;
use InvalidArgumentException;
use JsonException;
use stdClass;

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
        if ($input->items === [] || count($input->items) > 50) {
            throw new DomainProblem(ProblemCategory::Validation, 'notifications.batch_too_large', 'Notification batch requires between 1 and 50 items.');
        }
        if ($this->handler === null) {
            throw new DomainProblem(ProblemCategory::Unavailable, 'notifications.dispatch_unavailable', 'Notification batch handler is unavailable.');
        }

        $batch = [];
        foreach ($input->items as $item) {
            try {
                $payload = json_decode($item->payloadJson, false, 512, JSON_THROW_ON_ERROR);
            } catch (JsonException) {
                throw new DomainProblem(ProblemCategory::Validation, 'notifications.invalid_batch_item', 'Notification payloadJson must be valid JSON.');
            }
            if (!$payload instanceof stdClass) {
                throw new DomainProblem(ProblemCategory::Validation, 'notifications.invalid_batch_item', 'Notification payloadJson must decode to a JSON object.');
            }

            $obj = new stdClass();
            $obj->source_event_id = $item->sourceEventId;
            $obj->recipient_id = $item->recipientUserId;
            $obj->category = $item->category;
            $obj->urgency = $item->urgency;
            $obj->is_mandatory_immediate = $item->urgency === 'mandatory_immediate';
            $obj->coalescing_key = $item->coalescingKey;
            $obj->payload = $payload;
            $batch[] = $obj;
        }

        try {
            $accepted = $this->handler->handle($ctx->activeCompanyId?->value, $batch);
        } catch (InvalidArgumentException $e) {
            throw new DomainProblem(ProblemCategory::Validation, 'notifications.invalid_batch_item', $e->getMessage());
        }

        return new DispatchNotificationBatchOutput($accepted);
    }
}
