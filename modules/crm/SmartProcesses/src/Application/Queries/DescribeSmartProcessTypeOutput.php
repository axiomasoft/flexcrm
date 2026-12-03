<?php

declare(strict_types=1);

namespace FlexCrm\Modules\SmartProcesses\Application\Queries;

final readonly class DescribeSmartProcessTypeOutput
{
    /**
     * @param list<array<string, string|int|bool|null>> $pipelines
     * @param list<array<string, string|int|bool|null>> $stages
     * @param list<array<string, string|int|bool|null>> $fields
     */
    public function __construct(
        public string $processTypeId,
        public string $slug,
        public string $entityTypeKey,
        public string $title,
        public int $schemaVersion,
        public array $pipelines,
        public array $stages,
        public array $fields,
        public int $indexedFieldsUsed,
        public int $uniqueFieldsUsed,
    ) {}
}
