<?php

declare(strict_types=1);

namespace FlexCrm\Modules\DocumentVault\Application\Dtos;

final readonly class ReadDrivePageOutput
{
    /**
     * @param list<array<string, string>> $breadcrumbs
     * @param list<array<string, mixed>> $items
     */
    public function __construct(
        public array $breadcrumbs,
        public array $items,
        public ?string $nextCursor,
        public int $total,
    ) {}
}
