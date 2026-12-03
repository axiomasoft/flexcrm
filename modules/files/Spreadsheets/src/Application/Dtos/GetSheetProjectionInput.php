<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Spreadsheets\Application\Dtos;

final readonly class GetSheetProjectionInput
{
    public function __construct(
        public string $node,
        public string $sheetId,
        public string $range,
        public int|string $limit = 1_000,
    ) {}
}
