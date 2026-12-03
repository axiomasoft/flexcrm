<?php

declare(strict_types=1);

namespace FlexCrm\Modules\EntityDirectory\Application\Queries;

use FlexCrm\Modules\EntityDirectory\Application\Dto\EntityRelationDto;

final readonly class ListEntityRelationsOutput
{
    /**
     * @param list<EntityRelationDto> $relations
     */
    public function __construct(
        public array $relations,
        public ?string $nextAfterId = null,
    ) {}

    /**
     * @return array{relations: list<array{relation_id: string, source: array{type: string, id: string}, target: array{type: string, id: string}, relation_kind: string, metadata: array<string, string|int|bool|null>, relation_state: string, created_at: string}>, next_after_id: ?string}
     */
    #[\NoDiscard]
    public function toArray(): array
    {
        return [
            'relations' => array_map(
                static fn (EntityRelationDto $relation): array => $relation->toArray(),
                $this->relations,
            ),
            'next_after_id' => $this->nextAfterId,
        ];
    }
}
