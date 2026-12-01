<?php

declare(strict_types=1);

namespace FlexCrm\Modules\OfficeCollab\Domain\Exchange;

final readonly class DocxJob
{
    public function __construct(
        public string $id,
        public string $kind,
        public string $state,
        public ?string $output,
        public ?string $error,
        public int $generation,
        public int $position,
    ) {}
}
