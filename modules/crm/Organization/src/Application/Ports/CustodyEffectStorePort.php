<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Organization\Application\Ports;

use Closure;
use Throwable;

interface CustodyEffectStorePort
{
    public function refuseInsideTransaction(): void;

    /** @param array<string, mixed> $payload */
    public function canonicalDigest(array $payload): string;

    /**
     * @param  array<string, mixed>  $claims
     * @return array{
     *     account_id: string,
     *     incarnation: string,
     *     company_id: ?string,
     *     company_mode: string,
     *     actor_id: string,
     *     active_role_id: ?string,
     *     active_role_slug: ?string,
     *     issuer_cell: string,
     *     audience_cell: string,
     *     claims: array<string, mixed>
     * }
     */
    public function validateClaims(array $claims): array;

    /**
     * @param  array<string, mixed>  $input
     * @return array{id: string, scope_id: string, operation_id: string, status: string, remote_status: ?int}
     */
    public function prepareOperation(
        string $accountId,
        string $scopeId,
        string $kind,
        string $key,
        array $input,
    ): array;

    /**
     * @param  array<string, mixed>|null  $data
     */
    public function finalizeCas(
        string $id,
        string $scopeId,
        string $fromStatus,
        string $operationId,
        string $toStatus,
        bool $replayed = false,
        ?int $remoteStatus = null,
        ?array $data = null,
        ?string $error = null,
    ): bool;

    /**
     * @param  array<string, mixed>  $claims
     * @param  array<string, mixed>  $input
     * @return array{
     *     outcome: string,
     *     status: int,
     *     replayed: bool,
     *     error_code: ?string,
     *     data: array<string, mixed>
     * }
     */
    public function sendQuotaCommand(
        string $kind,
        array $claims,
        string $operationId,
        array $input,
        ?Closure $remainingMs = null,
    ): array;

    public function classifyPermanentFailure(Throwable $error): ?string;
}
