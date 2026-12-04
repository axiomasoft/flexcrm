<?php

declare(strict_types=1);

namespace FlexCrm\Modules\VerticalHost\Domain\ValueObjects;

use FlexCrm\Modules\Access\Contracts\ResolvedFieldPolicy;

final readonly class PlacementMatchContext
{
    /**
     * @param list<string> $activeCapabilities Granted 3-segment capability keys for the actor's active role
     * @param list<string> $assignedAppSlots Personal app seat slots (`app:<slug>`) assigned to the actor in `access.acc_app_seat_assignments`
     * @param list<string> $entitledTariffSlots Account-level active tariff slots (`plan:base`, `app:<slug>`)
     * @param list<string> $entitledFeatures Account-level active feature keys from `EntitlementSnapshot v2`
     * @param array<string, mixed>|null $rawSduiPayloadsByCode Optional pre-fetched SDUI payloads keyed by `placement_code`
     */
    public function __construct(
        public string $accountId,
        public string $actorUserId,
        public string $activeCompanyId,
        public string $slot,
        public ?string $entityRef = null,
        public int $roleEpoch = 1,
        public int $appSeatEpoch = 1,
        public array $activeCapabilities = [],
        public array $assignedAppSlots = [],
        public array $entitledTariffSlots = [],
        public array $entitledFeatures = [],
        public bool $isAccountOwner = false,
        public ?ResolvedFieldPolicy $fieldPolicy = null,
        public ?array $rawSduiPayloadsByCode = null,
    ) {}

    #[\NoDiscard]
    public function entityTypeKey(): ?string
    {
        if ($this->entityRef === null || trim($this->entityRef) === '') {
            return null;
        }
        $normalized = str_starts_with($this->entityRef, 'urn:flex:entity:')
            ? substr($this->entityRef, strlen('urn:flex:entity:'))
            : $this->entityRef;

        $parts = explode(':', $normalized, 2);

        return $parts[0] !== '' ? $parts[0] : null;
    }

    #[\NoDiscard]
    public function redisCacheKey(): string
    {
        $entitySegment = $this->entityRef !== null && $this->entityRef !== ''
            ? hash('xxh128', $this->slot.'|'.$this->entityRef)
            : $this->slot;

        return sprintf(
            '{ui:%s}:placements:%s:%s:%d:%d:%s',
            $this->accountId,
            $this->actorUserId,
            $this->activeCompanyId,
            $this->roleEpoch,
            $this->appSeatEpoch,
            $entitySegment,
        );
    }
}
