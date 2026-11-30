<?php

declare(strict_types=1);

namespace FlexChassis\Wire\Client;

use FlexChassis\Wire\WireRequest;
use FlexChassis\Wire\WireResponse;

interface WireTransportInterface
{
    /** @throws WireTransportException */
    public function send(WireRequest $request, string $audienceCell, int $timeoutMs): WireResponse;
}
