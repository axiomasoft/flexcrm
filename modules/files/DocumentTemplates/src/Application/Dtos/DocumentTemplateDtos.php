<?php

declare(strict_types=1);

namespace FlexCrm\Modules\DocumentTemplates\Application\Dtos;

final readonly class DocumentTemplatesPayloadOutput implements \JsonSerializable
{
    /**
     * @param array<array-key, mixed> $payload
     */
    public function __construct(
        public array $payload = [],
    ) {}

    /** @return array<array-key, mixed> */
    public function jsonSerialize(): array
    {
        return $this->payload;
    }
}

final readonly class ListDocumentTemplatesInput
{
    public function __construct(
        public ?string $after = null,
    ) {}
}

final readonly class GetDocumentTemplateInput
{
    public function __construct(
        public string $id,
    ) {}
}

final readonly class CreateDocumentTemplateInput
{
    /**
     * @param list<string> $schemaVariables
     */
    public function __construct(
        public string $code,
        public string $title,
        public string $engine,
        public string $entityScope,
        public string $sourceNodeId,
        public string $sourceRevisionId,
        public array $schemaVariables = [],
    ) {}
}

final readonly class UpdateDocumentTemplateInput
{
    /**
     * @param list<string> $schemaVariables
     */
    public function __construct(
        public string $id,
        public string $code,
        public string $title,
        public string $engine,
        public string $entityScope,
        public string $sourceNodeId,
        public string $sourceRevisionId,
        public array $schemaVariables = [],
    ) {}
}

final readonly class DeleteDocumentTemplateInput
{
    public function __construct(
        public string $id,
    ) {}
}

final readonly class RenderDocumentTemplateInput
{
    /**
     * @param array<string, mixed> $snapshot
     * @param list<string>|null $outputFormats
     * @param array<string, mixed>|null $legalHoldPolicy
     */
    public function __construct(
        public string $id,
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

final readonly class GetRenderJobStatusInput
{
    public function __construct(
        public string $job,
    ) {}
}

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
