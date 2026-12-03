<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Entitlements\Application\Snapshot;

final readonly class SnapshotWireRequestContext
{
    /** @param list<string>|null $capabilities */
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
        public ?array $capabilities = null,
    ) {}

    public function hasCapability(string $capability): bool
    {
        return $this->capabilities !== null && in_array($capability, $this->capabilities, true);
    }
}
