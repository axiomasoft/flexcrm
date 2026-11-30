<?php

declare(strict_types=1);

namespace FlexCrm\Modules\OrgStructure\Application\Ports;

interface IdentityWireGatewayPort
{
    public function refuseInsideTransaction(): void;

    /**
     * @param  array<string, mixed>  $claims
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public function issueInvitation(array $claims, string $operationId, array $input): array;

    /**
     * @param  array<string, mixed>  $claims
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public function invoke(
        string $operation,
        array $claims,
        string $operationId,
        array $input,
        ?string $key = null,
    ): array;

    /**
     * @param  array{
     *     account_id: string,
     *     scope_id: string,
     *     intent_kind: string,
     *     idempotency_key: string,
     *     operation_id: string,
     *     input_digest: string,
     *     canonical_payload_json: string
     * }  $intent
     */
    public function dispatchIntentHint(array $intent, ?string $traceparent = null): bool;
}
