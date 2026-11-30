<?php

declare(strict_types=1);

namespace FlexChassis\Outbox\Contracts;

use FlexChassis\Wire\Client\WireReceipt;

/**
 * External transport abstraction for 3-phase remote custody intents and effects.
 * Implementations MUST execute strictly outside any open database transaction.
 */
interface RemoteCustodyTransportInterface
{
    public function dispatch(RemoteCustodyRequest $request): WireReceipt;
}
