<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Spreadsheets\Contracts;

use stdClass;

final readonly class SheetProjectionResultDto
{
    /** @param list<stdClass> $ranges */
    public function __construct(
        public int $generation,
        public int $position,
        public string $contentHash,
        public array $ranges,
    ) {}
}
