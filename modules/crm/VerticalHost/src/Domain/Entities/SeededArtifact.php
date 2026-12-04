<?php

declare(strict_types=1);

namespace FlexCrm\Modules\VerticalHost\Domain\Entities;

use DateTimeImmutable;

final readonly class SeededArtifact
{
    public const array ALLOWED_KINDS = [
        'role_preset',
        'saved_view',
        'smart_process',
        'board_pipeline',
        'automation_rule',
        'typst_template',
        'settings_defaults',
        'placement_binding',
    ];

    public bool $isUserCustomized;

    public function __construct(
        public string $id,
        public string $accountId,
        public string $installedAppId,
        public string $artifactKind,
        public string $artifactKey,
        public ?string $targetEntityRef,
        public string $vendorVersion,
        public string $vendorPayloadSha256,
        public string $currentPayloadSha256,
        public DateTimeImmutable $syncedAt,
    ) {
        $this->isUserCustomized = ! hash_equals($this->vendorPayloadSha256, $this->currentPayloadSha256);
    }

    #[\NoDiscard]
    public function withUpgradedVendorPayload(
        string $newVendorVersion,
        string $newVendorSha256,
        DateTimeImmutable $syncedAt,
    ): self {
        $nextCurrentSha = $this->isUserCustomized
            ? $this->currentPayloadSha256
            : $newVendorSha256;

        return new self(
            id: $this->id,
            accountId: $this->accountId,
            installedAppId: $this->installedAppId,
            artifactKind: $this->artifactKind,
            artifactKey: $this->artifactKey,
            targetEntityRef: $this->targetEntityRef,
            vendorVersion: $newVendorVersion,
            vendorPayloadSha256: $newVendorSha256,
            currentPayloadSha256: $nextCurrentSha,
            syncedAt: $syncedAt,
        );
    }
}
