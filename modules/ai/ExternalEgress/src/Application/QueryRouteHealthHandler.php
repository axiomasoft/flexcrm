<?php

declare(strict_types=1);

namespace FlexCrm\Modules\ExternalEgress\Application;

use FlexChassis\Wire\Server\WireCall;
use FlexCrm\Modules\ExternalEgress\Contracts\GovernedEgressPort;
use FlexCrm\Modules\ExternalEgress\Domain\ProviderRoutePolicy;
use InvalidArgumentException;

final readonly class QueryRouteHealthHandler
{
    public function __construct(private GovernedEgressPort $egress) {}

    public function execute(WireCall $call, array $input): array
    {
        $provider = $input['provider'] ?? null;
        if (!in_array($provider, ProviderRoutePolicy::PROVIDERS, true)) {
            throw new InvalidArgumentException('A Construction provider is required.');
        }
        return $this->egress->health($call, $provider);
    }
}
