<?php

declare(strict_types=1);

namespace FlexCrm\Modules\AgentRuntime\Domain\Contracts;

/**
 * Domain contract for Step 2 of `AgentHubMeteredModelTransport` (152-FZ PII tokenization).
 * Implemented in `E10.3` by `PiiVaultGateway` over `acc_<hex>.ai.ai_pii_map` using a short
 * autonomous tenant transaction that commits strictly before any external network I/O (`S04`).
 *
 * Pure role name without `*Port`/`*Interface`/`*Contract` suffix (`CF-04`).
 */
interface PiiMasker
{
    /**
     * Masks personal data in the outbound model request payload inside a short autonomous TX.
     *
     * @param array<string, mixed> $modelRequest
     * @param array<string, mixed> $scopeContext
     * @return array{
     *   masked_request: array<string, mixed>,
     *   token_count: int,
     *   pii_map_id: ?string
     * }
     */
    #[\NoDiscard]
    public function maskModelRequest(array $modelRequest, array $scopeContext): array;
}
