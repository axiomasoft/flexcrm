<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Entitlements\Application\Snapshot;

final readonly class SnapshotWireRequestContext
{
    public function __construct(
        public string $accountId,
        public string $incarnation,
        public string $actorId,
        public string $issuerCell,
        public ?string $activeRoleSlug,
        public int $policyEpoch,
        public string $operationId,
        public string $operationName,
        public bool $mutation,
        public ?string $requestedSlot = null,
    ) {}
}
