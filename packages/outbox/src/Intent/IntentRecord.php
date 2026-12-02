<?php

declare(strict_types=1);

namespace FlexChassis\Outbox\Intent;

/**
 * Immutable claimed or stored intent record from `<schema>.carrier_intents`.
 */
final readonly class IntentRecord
{
    public function __construct(
        public string $id,
        public string $accountId,
        public ?string $scopeId,
        public string $intentKind,
        public string $idempotencyKey,
        public string $operationId,
        public string $inputDigest,
        public string $canonicalPayloadJson,
        public IntentState $state,
        public int $attempts,
        public int $fencingToken,
        public ?string $leaseToken,
        public ?string $leaseExpiresAtRaw,
        public ?string $expiresAtRaw,
        public ?bool $remoteReplayed,
        public bool $expiredAtClaim = false,
    ) {}
}
