<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Spreadsheets\Contracts;

use InvalidArgumentException;

final readonly class SheetRangeDto
{
    /** @param list<string> $fields */
    public function __construct(
        public string $sheet,
        public string $range,
        public int $limit = 1_000,
        public array $fields = [],
    ) {
        if ($sheet === '' || strlen($sheet) > 255 || $limit < 1 || $limit > 10_000 || !array_is_list($fields)) {
            throw new InvalidArgumentException('Invalid sheet range selection.');
        }
    }
}
