<?php

declare(strict_types=1);

namespace FlexCrm\Modules\EntityDirectory\Application\Queries;

final readonly class ExistsBatchOutput
{
    /**
     * @param list<array{type: string, id: string, exists: bool}> $results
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
        return ['results' => $this->results];
    }
}
