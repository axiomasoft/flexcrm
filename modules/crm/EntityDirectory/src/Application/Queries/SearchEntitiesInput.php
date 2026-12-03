<?php

declare(strict_types=1);

namespace FlexCrm\Modules\EntityDirectory\Application\Queries;

/**
 * `entities.search` request body. `min_lsn` is the optional read-your-writes token (PG LSN `X/Y`) that makes
 * replica reads execute `WAIT FOR LSN ... WITH (TIMEOUT '2s')` first.
 */
final readonly class SearchEntitiesInput
{
    /**
     * @param list<string> $entityTypes optional type filter (`<domain>.<entity>` keys)
     */
    public function __construct(
        public string $query,
        public array $entityTypes = [],
        public int $limit = 20,
        public ?string $minLsn = null,
    ) {}
}
