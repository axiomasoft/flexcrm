<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Sales\Application\Dtos;

final readonly class CheckEntitiesExistBatchOutput
{
    /**
     * @param list<string> $existingIds
     * @param list<string> $orphanedIds
     */
    public function __construct(
        public array $existingIds,
        public array $orphanedIds,
    ) {}
}
