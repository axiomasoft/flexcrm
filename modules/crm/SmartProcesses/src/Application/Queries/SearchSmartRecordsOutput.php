<?php

declare(strict_types=1);

namespace FlexCrm\Modules\SmartProcesses\Application\Queries;

final readonly class SearchSmartRecordsOutput
{
    /**
     * @param list<array<string, string|int|bool|null>> $items
     * @param list<string> $flsMaskedFields
     */
    public function __construct(
        public string $entityTypeKey,
        public array $items,
        public int $total,
        public int $limit,
        public int $offset,
        public array $flsMaskedFields = [],
    ) {}

    /**
     * @return array{entity_type_key: string, items: list<array<string, string|int|bool|null>>, total: int, limit: int, offset: int, _fls_masked_fields: list<string>}
     */
    #[\NoDiscard]
    public function toArray(): array
    {
        return [
            'entity_type_key' => $this->entityTypeKey,
            'items' => $this->items,
            'total' => $this->total,
            'limit' => $this->limit,
            'offset' => $this->offset,
            '_fls_masked_fields' => $this->flsMaskedFields,
        ];
    }
}
