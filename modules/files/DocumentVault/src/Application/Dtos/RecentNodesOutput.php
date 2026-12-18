<?php

declare(strict_types=1);

namespace FlexCrm\Modules\DocumentVault\Application\Dtos;

final readonly class RecentNodesOutput
{
    /** @param list<array<string, mixed>> $items */
    public function __construct(public array $items, public ?string $nextCursor) {}
}
