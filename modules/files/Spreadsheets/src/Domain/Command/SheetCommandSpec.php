<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Spreadsheets\Domain\Command;

use stdClass;

final readonly class SheetCommandSpec
{
    /** @param list<stdClass> $commands */
    public function __construct(
        public string $id,
        public string $policy,
        public int $generation,
        public ?string $ifMatch,
        public array $commands,
    ) {}
}
