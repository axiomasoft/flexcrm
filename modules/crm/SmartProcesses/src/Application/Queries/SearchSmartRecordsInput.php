<?php

declare(strict_types=1);

namespace FlexCrm\Modules\SmartProcesses\Application\Queries;

/**
 * Input DTO for `smart_process.records.search` (`sp_search_records`, leakproof sidecar query).
 *
 * `filtersJson` carries a JSON array of `{field_uid, op, value}` objects.
 */
final readonly class SearchSmartRecordsInput
{
    public function __construct(
        public string $typeSlug,
        public string $filtersJson = '[]',
        public ?string $sortFieldUid = null,
        public string $sortDirection = 'asc',
        public int $limit = 20,
        public int $offset = 0,
    ) {}

    /**
     * @param list<array{field_uid: string, op: string, value: mixed}> $filters
     */
    #[\NoDiscard]
    public static function fromFilters(
        string $typeSlug,
        array $filters = [],
        ?string $sortFieldUid = null,
        string $sortDirection = 'asc',
        int $limit = 20,
        int $offset = 0,
    ): self {
        return new self(
            typeSlug: $typeSlug,
            filtersJson: json_encode($filters, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
            sortFieldUid: $sortFieldUid,
            sortDirection: $sortDirection,
            limit: $limit,
            offset: $offset,
        );
    }
}
