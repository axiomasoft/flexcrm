<?php

declare(strict_types=1);

namespace FlexCrm\Modules\OfficeCollab\Domain\Exchange;

final readonly class DocxSource
{
    /** @param array<string, mixed>|null $document */
    public function __construct(
        public string $drive,
        public int $generation,
        public int $position,
        public ?array $document,
    ) {}
}
