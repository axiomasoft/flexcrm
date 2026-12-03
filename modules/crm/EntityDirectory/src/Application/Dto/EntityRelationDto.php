<?php

declare(strict_types=1);

namespace FlexCrm\Modules\EntityDirectory\Application\Dto;

final readonly class EntityRelationDto
{
    /**
     * @param array<string, string|int|bool|null> $metadata
     */
    public function __construct(
        public string $relation_id,
        public EntityRefDto $source,
        public EntityRefDto $target,
        public string $relation_kind,
        public array $metadata,
        public string $relation_state,
        public string $created_at,
    ) {}

    /**
     * @param array<string, mixed> $record
     */
    #[\NoDiscard]
    public static function fromArray(array $record): self
    {
        $src = is_array($record['source'] ?? null) ? $record['source'] : [];
        $tgt = is_array($record['target'] ?? null) ? $record['target'] : [];
        /** @var array<string, string|int|bool|null> $metadata */
        $metadata = is_array($record['metadata'] ?? null) ? $record['metadata'] : [];

        return new self(
            relation_id: (string) ($record['relation_id'] ?? ''),
            source: new EntityRefDto((string) ($src['type'] ?? ''), (string) ($src['id'] ?? '')),
            target: new EntityRefDto((string) ($tgt['type'] ?? ''), (string) ($tgt['id'] ?? '')),
            relation_kind: (string) ($record['relation_kind'] ?? ''),
            metadata: $metadata,
            relation_state: (string) ($record['relation_state'] ?? ''),
            created_at: (string) ($record['created_at'] ?? ''),
        );
    }

    /**
     * @return array{relation_id: string, source: array{type: string, id: string}, target: array{type: string, id: string}, relation_kind: string, metadata: array<string, string|int|bool|null>, relation_state: string, created_at: string}
     */
    #[\NoDiscard]
    public function toArray(): array
    {
        return [
            'relation_id' => $this->relation_id,
            'source' => $this->source->toArray(),
            'target' => $this->target->toArray(),
            'relation_kind' => $this->relation_kind,
            'metadata' => $this->metadata,
            'relation_state' => $this->relation_state,
            'created_at' => $this->created_at,
        ];
    }
}
