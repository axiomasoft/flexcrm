<?php

declare(strict_types=1);

namespace FlexCrm\Modules\EntityDirectory\Application\Actions;

/**
 * `entities.relations.link` request body (actor and company come from the signed OperationContext).
 *
 * `metadataJson` carries a flat, non-PII JSON object encoded as text (<= 16 keys, <= 4 KiB JCS), matching the
 * strict boundary schema pattern used by Settings inputs (`additionalProperties: false`).
 */
final readonly class LinkEntitiesInput
{
    public function __construct(
        public string $sourceType,
        public string $sourceId,
        public string $targetType,
        public string $targetId,
        public string $relationKind = 'related',
        public string $metadataJson = '{}',
    ) {}

    /**
     * @param array<string, string|int|bool|null> $metadata
     */
    #[\NoDiscard]
    public static function fromMetadata(
        string $sourceType,
        string $sourceId,
        string $targetType,
        string $targetId,
        string $relationKind = 'related',
        array $metadata = [],
    ): self {
        return new self(
            sourceType: $sourceType,
            sourceId: $sourceId,
            targetType: $targetType,
            targetId: $targetId,
            relationKind: $relationKind,
            metadataJson: $metadata === []
                ? '{}'
                : json_encode($metadata, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
        );
    }

    /**
     * Canonical request projection hashed (RFC 8785 JCS) into `entities.idempotency_keys.request_jcs_hash`.
     *
     * @param array<string, string|int|bool|null> $canonicalMetadata
     * @return array{operation: string, source_type: string, source_id: string, target_type: string, target_id: string, relation_kind: string, metadata: array<string, string|int|bool|null>}
     */
    #[\NoDiscard]
    public function canonicalRequest(array $canonicalMetadata = []): array
    {
        return [
            'operation' => 'entities.relations.link',
            'source_type' => $this->sourceType,
            'source_id' => $this->sourceId,
            'target_type' => $this->targetType,
            'target_id' => $this->targetId,
            'relation_kind' => $this->relationKind,
            'metadata' => $canonicalMetadata,
        ];
    }
}
