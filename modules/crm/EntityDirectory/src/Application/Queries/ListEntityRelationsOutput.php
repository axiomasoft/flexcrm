<?php

declare(strict_types=1);

namespace FlexCrm\Modules\EntityDirectory\Application\Queries;

final readonly class ListEntityRelationsOutput
{
    /**
     * @param list<array{
     *     relation_id: string,
     *     source: array{type: string, id: string},
     *     target: array{type: string, id: string},
     *     relation_kind: string,
     *     metadata: array<string, mixed>,
     *     relation_state: string,
     *     created_at: string
     * }> $relations
     */
    public function __construct(
        public array $relations,
        public ?string $nextAfterId = null,
    ) {}
}
