<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Organization\Application\Ports;

interface CustodyIntentStore
{
    /**
     * @param  array<string, mixed>  $payload
     * @return array{
     *     account_id: string,
     *     scope_id: string,
     *     intent_kind: string,
     *     idempotency_key: string,
     *     operation_id: string,
     *     input_digest: string,
     *     canonical_payload_json: string
     * }
     */
    public function enqueue(
        string $accountId,
        string $scopeId,
        string $intentKind,
        string $idempotencyKey,
        array $payload,
    ): array;

    public function schedulePostResponse(callable $callback): void;
}
