<?php

declare(strict_types=1);

namespace FlexCrm\Modules\AgentRuntime\Infrastructure\Metering;

use FlexChassis\Wire\Client\WireReceipt;
use FlexChassis\Wire\Signing\WireContext;

interface MeteringWirePort
{
    /** @param array<string, mixed> $payload */
    public function call(WireContext $context, string $operation, string $key, array $payload): WireReceipt;
}
