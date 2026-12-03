<?php

declare(strict_types=1);

namespace FlexCrm\Modules\EntityDirectory\Application\Actions;

/**
 * `entities.relations.link` request body (actor and company come from the signed OperationContext).
 */
final readonly class LinkEntitiesInput
{
    /**
     * @param array<string, string|int|bool|null> $metadata flat, non-PII edge annotations (<= 16 keys, <= 4 KiB JCS)
     */
    public function __construct(
        public string $sourceType,
        public string $sourceId,
        public string $targetType,
        public string $targetId,
        public string $relationKind = 'related',
        public array $metadata = [],
    ) {}

    /**
     * Canonical request projection hashed (RFC 8785 JCS) into `entities.idempotency_keys.request_jcs_hash`.
     *
     * @return array{operation: string, source_type: string, source_id: string, target_type: string, target_id: string, relation_kind: string, metadata: array<string, string|int|bool|null>}
     */
    #[\NoDiscard]
    public function canonicalRequest(): array
    {
        return [
            'operation' => 'entities.relations.link',
            'source_type' => $this->sourceType,
            'source_id' => $this->sourceId,
            'target_type' => $this->targetType,
            'target_id' => $this->targetId,
            'relation_kind' => $this->relationKind,
            'metadata' => $this->metadata,
        ];
    }
}
