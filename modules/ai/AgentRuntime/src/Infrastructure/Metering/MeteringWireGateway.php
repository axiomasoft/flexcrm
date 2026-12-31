<?php

declare(strict_types=1);

namespace FlexCrm\Modules\AgentRuntime\Infrastructure\Metering;

use FlexCMS\Wire\Client\WireReceipt;
use FlexCMS\Wire\Signing\WireContext;

interface MeteringWireGateway
{
    /** @param array<string, mixed> $payload */
    public function call(WireContext $context, string $operation, string $key, array $payload): WireReceipt;
}
