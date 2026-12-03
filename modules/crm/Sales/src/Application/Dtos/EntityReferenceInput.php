<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Sales\Application\Dtos;

final readonly class EntityReferenceInput
{
    public function __construct(
        public string $entityType,
        public string $entityId,
    ) {}
}
