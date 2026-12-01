<?php

declare(strict_types=1);

namespace FlexCrm\Modules\ExternalEgress\Domain;

use LogicException;

final class LlmSseProxymaProhibition
{
    public static function assertEnabled(array $policy): void
    {
        if (($policy['llm_sse_streaming_allowed'] ?? null) !== false
            || ($policy['follow_redirects'] ?? null) !== false || ($policy['forbid_socks5h'] ?? null) !== true
            || ($policy['ssrf_ip_pinning'] ?? null) !== true || ($policy['dns_outside_transaction'] ?? null) !== true) {
            throw new LogicException('Proxyma requires buffered, pinned egress with DNS at transaction level zero.');
        }
    }
}
