<?php

declare(strict_types=1);

namespace FlexCrm\Modules\DocumentTemplates\Application\Dtos;

final readonly class RenderSnapshotInput
{
    /**
     * @param array<string, mixed> $snapshot
     * @param list<string>|null $outputFormats
     * @param array<string, mixed>|null $legalHoldPolicy
     */
    public function __construct(
        public string $templateCode,
        public string $targetDriveId,
        public string $targetFolderNodeId,
        public array $snapshot,
        public ?string $outputFormat = null,
        public ?array $outputFormats = null,
        public ?string $dataSnapshotSha256 = null,
        public ?array $legalHoldPolicy = null,
        public ?string $sourceEntityType = null,
        public ?string $sourceEntityId = null,
        public ?string $idempotencyKey = null,
    ) {}
}
