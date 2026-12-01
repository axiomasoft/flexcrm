<?php

declare(strict_types=1);

namespace FlexCrm\Modules\ExternalEgress\Contracts;

interface WebhookEgressPort
{
    /** @param array<string, string> $headers @return array<string, mixed> */
    public function deliver(string $subscription, string $url, string $body, array $headers): array;
}
