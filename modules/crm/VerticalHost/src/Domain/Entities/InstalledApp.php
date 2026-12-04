<?php

declare(strict_types=1);

namespace FlexCrm\Modules\VerticalHost\Domain\Entities;

use DateTimeImmutable;
use FlexCrm\Modules\VerticalHost\Domain\ValueObjects\AppCode;
use FlexCrm\Modules\VerticalHost\Domain\ValueObjects\AppLifecycleState;

final readonly class InstalledApp
{
    /**
     * @param array<string, mixed> $manifestSnapshot
     */
    public function __construct(
        public string $id,
        public string $accountId,
        public AppCode $appCode,
        public string $slug,
        public string $deliveryTier,
        public string $trustTier,
        public string $tariffSlot,
        public ?string $companionExternalSlot,
        public AppLifecycleState $lifecycleState,
        public string $installedVersion,
        public string $seedChecksumSha256,
        public array $manifestSnapshot,
        public string $installedBy,
        public DateTimeImmutable $installedAt,
        public DateTimeImmutable $updatedAt,
        public ?string $servicePrincipalId = null,
        public ?string $offboardArchiveS3Uri = null,
        public ?DateTimeImmutable $purgeEligibleAfter = null,
    ) {}

    #[\NoDiscard]
    public function withState(
        AppLifecycleState $nextState,
        DateTimeImmutable $updatedAt,
        ?string $installedVersion = null,
        ?string $seedChecksumSha256 = null,
        ?array $manifestSnapshot = null,
        ?string $offboardArchiveS3Uri = null,
        ?DateTimeImmutable $purgeEligibleAfter = null,
    ): self {
        return new self(
            id: $this->id,
            accountId: $this->accountId,
            appCode: $this->appCode,
            slug: $this->slug,
            deliveryTier: $this->deliveryTier,
            trustTier: $this->trustTier,
            tariffSlot: $this->tariffSlot,
            companionExternalSlot: $this->companionExternalSlot,
            lifecycleState: $nextState,
            installedVersion: $installedVersion ?? $this->installedVersion,
            seedChecksumSha256: $seedChecksumSha256 ?? $this->seedChecksumSha256,
            manifestSnapshot: $manifestSnapshot ?? $this->manifestSnapshot,
            installedBy: $this->installedBy,
            installedAt: $this->installedAt,
            updatedAt: $updatedAt,
            servicePrincipalId: $this->servicePrincipalId,
            offboardArchiveS3Uri: $offboardArchiveS3Uri ?? $this->offboardArchiveS3Uri,
            purgeEligibleAfter: $purgeEligibleAfter ?? $this->purgeEligibleAfter,
        );
    }
}
