<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Entitlements\Application\Snapshot;

use LogicException;

final readonly class SnapshotWireIdentity
{
    public function __construct(
        public string $operation,
        public string $key,
        public string $incarnation,
        public string $fingerprint,
    ) {}

    public static function create(
        string $operation,
        ?string $idempotencyKey,
        string $incarnation,
        string $inputHash,
        string $issuerCell,
        string $actorId,
        ?string $companyId,
        string $companyMode,
        ?string $activeRoleId,
        ?string $activeRoleSlug,
    ): self {
        return new self(
            $operation,
            $idempotencyKey ?? throw new LogicException('Entitlement mutations require an idempotency key.'),
            $incarnation,
            hash('sha256', json_encode([
                $inputHash, $issuerCell, $actorId, $companyId,
                $companyMode, $activeRoleId, $activeRoleSlug,
            ], JSON_THROW_ON_ERROR)),
        );
    }

    /** @return array{operation: string, idempotency_key: string, incarnation: string, fingerprint: string} */
    public function fields(): array
    {
        return [
            'operation' => $this->operation,
            'idempotency_key' => $this->key,
            'incarnation' => $this->incarnation,
            'fingerprint' => $this->fingerprint,
        ];
    }
}
