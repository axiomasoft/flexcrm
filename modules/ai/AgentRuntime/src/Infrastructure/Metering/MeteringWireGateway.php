<?php

declare(strict_types=1);

namespace FlexCrm\Modules\AgentRuntime\Infrastructure\Metering;

use Flex\Wire\Client\WireReceipt;
use Flex\Wire\Signing\WireContext;

interface MeteringWireGateway
{
    /** @param array<string, mixed> $payload */
    public function call(WireContext $context, string $operation, string $key, array $payload): WireReceipt;
}
