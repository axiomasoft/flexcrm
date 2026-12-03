<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Sales\Application\Dtos;

final readonly class CheckEntitiesExistBatchInput
{
    /**
     * @param list<EntityReferenceInput> $refs
     */
    public function __construct(
        public array $refs,
    ) {}
}
