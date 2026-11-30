<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Entitlements\Application\Snapshot;

use FlexChassis\Wire\Server\WireCall;
use LogicException;

final readonly class SnapshotWireIdentity
{
    public function __construct(
        public string $operation,
        public string $key,
        public string $incarnation,
        public string $fingerprint,
    ) {}

    public static function fromCall(WireCall $call): self
    {
        $scope = $call->context;

        return new self(
            $call->operation->name,
            $call->idempotencyKey ?? throw new LogicException('Entitlement mutations require an idempotency key.'),
            $scope->incarnation,
            hash('sha256', json_encode([
                $call->inputHash->value, $scope->issuerCell, $scope->actorId, $scope->companyId,
                $scope->companyMode->value, $scope->activeRoleId, $scope->activeRoleSlug,
            ], JSON_THROW_ON_ERROR)),
        );
    }

    public function fields(): array
    {
        return ['operation' => $this->operation, 'idempotency_key' => $this->key,
            'incarnation' => $this->incarnation, 'fingerprint' => $this->fingerprint];
    }
}
