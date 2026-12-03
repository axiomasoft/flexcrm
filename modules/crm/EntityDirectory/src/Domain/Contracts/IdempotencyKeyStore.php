<?php

declare(strict_types=1);

namespace FlexCrm\Modules\EntityDirectory\Domain\Contracts;

/**
 * `entities.idempotency_keys` replay store (S01 replay fences, S02 RFC 8785 JCS request hashes).
 *
 * `claim()` executes the PG 19 single round trip
 * `INSERT ... ON CONFLICT (account_scope, idempotency_key) DO SELECT FOR UPDATE RETURNING ..., (old.idempotency_key IS NULL) AS is_new`
 * which both inserts a fresh key and row-locks an existing one. A replay with a different JCS hash fails with
 * `DomainProblem('entities.idempotency_payload_mismatch', 409)`.
 *
 * @phpstan-type IdempotencyClaim array{
 *     is_new: bool,
 *     status_code: ?int,
 *     response_payload: ?array<string, mixed>
 * }
 */
interface IdempotencyKeyStore
{
    public const int DEFAULT_TTL_SECONDS = 86_400;

    /**
     * @param string $requestJcsSha256Hex lowercase hex SHA-256 of the RFC 8785 canonical request
     * @return IdempotencyClaim
     */
    public function claim(string $accountScope, string $idempotencyKey, string $requestJcsSha256Hex, int $ttlSeconds = self::DEFAULT_TTL_SECONDS): array;

    /**
     * Stores the final response of a claimed key so later replays return it verbatim.
     *
     * @param array<string, mixed> $responsePayload
     */
    public function complete(string $accountScope, string $idempotencyKey, int $statusCode, array $responsePayload): void;
}
