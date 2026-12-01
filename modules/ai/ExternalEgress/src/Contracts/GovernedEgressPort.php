<?php

declare(strict_types=1);

namespace FlexCrm\Modules\ExternalEgress\Contracts;

use FlexChassis\Wire\Server\WireCall;

interface GovernedEgressPort
{
    /** @return array{status: string} */
    public function send(WireCall $call, string $permit, string $payload, string $signature, string $thumbprint): array;

    /** @return array<string, string> */
    public function health(WireCall $call, string $provider): array;
}
