<?php

declare(strict_types=1);

namespace FlexCrm\Modules\EntityDirectory\Application\Queries;

use FlexCrm\Modules\EntityDirectory\Application\Dto\EntityExistsItemDto;

final readonly class ExistsBatchOutput
{
    /**
     * @param list<EntityExistsItemDto> $results
     */
    public function __construct(
        public array $results,
    ) {}

    /**
     * @return array{results: list<array{type: string, id: string, exists: bool}>}
     */
    #[\NoDiscard]
    public function toArray(): array
    {
        return [
            'results' => array_map(
                static fn (EntityExistsItemDto $item): array => $item->toArray(),
                $this->results,
            ),
        ];
    }
}
