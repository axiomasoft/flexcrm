<?php

declare(strict_types=1);

namespace FlexCrm\Modules\SmartProcesses\Application\Queries;

final readonly class ListEntitySchemaOutput
{
    /**
     * @param list<array<string, string|int|bool|null>> $fields
     * @param list<array<string, string|int|bool|null>> $cardLayouts
     */
    public function __construct(
        public string $entityTypeKey,
        public array $fields,
        public array $cardLayouts,
        public int $indexedFieldsUsed,
        public int $maxIndexedFields,
        public int $uniqueFieldsUsed,
        public int $maxUniqueFields,
    ) {}
}
