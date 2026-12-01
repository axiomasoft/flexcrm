<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Messenger\Infrastructure\Access;

use FlexChassis\Wire\Client\WireTransportException;
use FlexChassis\Wire\Client\WireTransportInterface;
use FlexChassis\Wire\WireRequest;
use FlexChassis\Wire\WireResponse;

final readonly class BoundedAclWireTransport implements WireTransportInterface
{
    public function __construct(private WireTransportInterface $transport, private int $expiresAt) {}

    public function send(WireRequest $request, string $audienceCell, int $timeoutMs): WireResponse
    {
        $remaining = intdiv($this->expiresAt - hrtime(true), 1_000_000);
        if ($remaining < 1) {
            throw WireTransportException::timeout();
        }

        return $this->transport->send($request, $audienceCell, min($timeoutMs, $remaining));
    }
}
