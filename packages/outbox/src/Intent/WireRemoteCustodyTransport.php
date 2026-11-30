<?php

declare(strict_types=1);

namespace FlexChassis\Outbox\Intent;

use Closure;
use FlexChassis\Outbox\Contracts\RemoteCustodyRequest;
use FlexChassis\Outbox\Contracts\RemoteCustodyTransportInterface;
use FlexChassis\Wire\Client\WireClient;
use FlexChassis\Wire\Client\WireDeadlineBudget;
use FlexChassis\Wire\Client\WireDeadlineClass;
use FlexChassis\Wire\Client\WireReceipt;
use FlexChassis\Wire\Signing\WireContext;
use FlexChassis\Wire\WireOperation;

/**
 * RemoteCustodyTransportInterface adapter over WireClient enforcing transaction checks
 * and preserving #[\NoDiscard] WireReceipt propagation.
 */
final readonly class WireRemoteCustodyTransport implements RemoteCustodyTransportInterface
{
    /**
     * @param  Closure(RemoteCustodyRequest): WireOperation  $resolveOperation
     * @param  Closure(RemoteCustodyRequest): WireContext  $resolveContext
     */
    public function __construct(
        private WireClient $client,
        private Closure $resolveOperation,
        private Closure $resolveContext,
        private WireDeadlineClass $deadlineClass = WireDeadlineClass::Standard,
    ) {}

    public function dispatch(RemoteCustodyRequest $request): WireReceipt
    {
        $this->client->refuseInsideTransaction();

        $operation = ($this->resolveOperation)($request);
        $context = ($this->resolveContext)($request);
        $budget = WireDeadlineBudget::start($this->deadlineClass->value);

        $receipt = $this->client->call(
            operation: $operation,
            context: $context,
            operationId: $request->operationId,
            idempotencyKey: $request->idempotencyKey,
            json: $request->canonicalPayloadJson,
            traceparent: $request->traceparent,
            class: $this->deadlineClass,
            budget: $budget,
        );

        return $receipt;
    }
}
