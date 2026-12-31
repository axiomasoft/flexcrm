<?php

declare(strict_types=1);

namespace FlexCrm\Modules\AgentRuntime\Infrastructure\Metering;

use Flex\Wire\Client\WireClient;
use Flex\Wire\Client\WireReceipt;
use Flex\Wire\Signing\WireContext;
use Flex\Wire\WireOperation;
use Illuminate\Support\Str;

final readonly class WireMeteringClient implements MeteringWireGateway
{
    public function __construct(private WireClient $client) {}

    public function call(WireContext $context, string $operation, string $key, array $payload): WireReceipt
    {
        return $this->client->call(
            new WireOperation('cp.ai_metering.'.str_replace('-', '_', $operation), 'POST', '/internal/v1/ai-metering/'.$operation),
            $context,
            (string) Str::uuid7(),
            $key,
            json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES),
        );
    }
}
