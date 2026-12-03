<?php

declare(strict_types=1);

namespace FlexCrm\Modules\SmartProcesses\Application\Queries;

final readonly class ListSmartProcessTypesOutput
{
    /**
     * @param list<array<string, string|int|bool|null>> $items
     */
    public function __construct(
        public array $items,
        public int $total,
    ) {}
}
