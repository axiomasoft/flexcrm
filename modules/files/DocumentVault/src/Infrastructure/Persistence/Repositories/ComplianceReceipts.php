<?php

declare(strict_types=1);

namespace FlexCrm\Modules\DocumentVault\Infrastructure\Persistence\Repositories;

use DateTimeImmutable;
use FlexCrm\Modules\DocumentVault\Domain\Problems\DocumentVaultProblems;
use Illuminate\Database\Connection;
use Illuminate\Support\Str;

final class ComplianceReceipts
{
    public const ERASURE = 'files.nodes.request_erasure';

    public static function replay(
        Connection $tx,
        string $accountId,
        string $operationId,
        string $key,
        string $digest,
        DateTimeImmutable $now,
    ): ?array {
        $query = $tx->table('files.compliance_idempotency_keys')->where([
            'account_id' => $accountId, 'operation_id' => $operationId, 'idempotency_key' => $key,
        ]);
        $receipt = $query->lockForUpdate()->first(['request_jcs_digest', 'expires_at', 'response_payload']);
        if ($receipt === null) {
            return null;
        }
        if (new DateTimeImmutable($receipt->expires_at) <= $now) {
            // Erasure keys are single-use even after the replay window closes.
            if ($operationId === self::ERASURE) {
                throw DocumentVaultProblems::fromCode('idempotency_key_expired', 422, detail: 'Erasure 30-day idempotency key has expired.');
            }
            $query->delete();

            return null;
        }
        if (! hash_equals($receipt->request_jcs_digest, $digest)) {
            throw DocumentVaultProblems::fromCode('idempotency_payload_mismatch', 409,
                detail: 'Idempotency key was already used with a divergent RFC 8785 JCS payload.');
        }

        return json_decode($receipt->response_payload, true, flags: JSON_THROW_ON_ERROR);
    }

    public static function store(
        Connection $tx,
        string $accountId,
        string $operationId,
        string $key,
        string $digest,
        array $payload,
        DateTimeImmutable $expiresAt,
    ): void {
        $tx->table('files.compliance_idempotency_keys')->upsert([[
            'id' => (string) Str::uuid7(),
            'account_id' => $accountId,
            'operation_id' => $operationId,
            'idempotency_key' => $key,
            'request_jcs_digest' => $digest,
            'response_payload' => json_encode($payload, JSON_THROW_ON_ERROR),
            'expires_at' => $expiresAt->format('Y-m-d H:i:s.uP'),
        ]], ['account_id', 'operation_id', 'idempotency_key'], ['request_jcs_digest', 'response_payload', 'expires_at']);
    }
}
