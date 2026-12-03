<?php

declare(strict_types=1);

namespace FlexCrm\Modules\EntityDirectory\Application\Queries;

final readonly class SearchEntitiesOutput
{
    /**
     * @param list<array{type: string, id: string, title: string, matched_via: string, redacted_badge: bool}> $hits
     *     authority-approved hits in relevance order
     */
    public function __construct(
        public array $hits,
    ) {}

    /**
     * @return array{hits: list<array{type: string, id: string, title: string, matched_via: string, redacted_badge: bool}>}
     */
    #[\NoDiscard]
    public function toArray(): array
    {
        return ['hits' => $this->hits];
    }
}
