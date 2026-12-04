<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Workflows\Domain\Contracts;

/**
 * Anti-SSRF external egress gateway (`Proxyma` / Standard Webhooks) executed strictly outside PG TX (`S04`).
 */
interface ExternalEgressGateway
{
    /**
     * @param array<string, string> $headers
     * @return array{status_code: int, body: string}
     */
    #[\NoDiscard]
    public function send(
        string $accountId,
        string $method,
        string $url,
        array $headers,
        string $body,
        int $timeoutMs = 5000,
    ): array;
}
