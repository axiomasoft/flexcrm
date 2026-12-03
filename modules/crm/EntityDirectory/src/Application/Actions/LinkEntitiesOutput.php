<?php

declare(strict_types=1);

namespace FlexCrm\Modules\EntityDirectory\Application\Actions;

use FlexCrm\Modules\EntityDirectory\Application\Dto\EntityRelationDto;

final readonly class LinkEntitiesOutput
{
    public function __construct(
        public EntityRelationDto $relation,
        public bool $changed,
        public bool $replayed = false,
    ) {}

    /**
     * @return array{relation: array{relation_id: string, source: array{type: string, id: string}, target: array{type: string, id: string}, relation_kind: string, metadata: array<string, string|int|bool|null>, relation_state: string, created_at: string}, changed: bool}
     */
    #[\NoDiscard]
    public function toArray(): array
    {
        return ['relation' => $this->relation->toArray(), 'changed' => $this->changed];
    }

    /**
     * Rebuilds the cached response of an idempotent replay.
     *
     * @param array<string, mixed> $payload
     */
    #[\NoDiscard]
    public static function fromReplay(array $payload): self
    {
        $relation = is_array($payload['relation'] ?? null) ? $payload['relation'] : [];

        return new self(EntityRelationDto::fromArray($relation), ($payload['changed'] ?? false) === true, replayed: true);
    }
}
