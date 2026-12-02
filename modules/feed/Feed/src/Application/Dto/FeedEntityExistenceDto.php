<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Feed\Application\Dto;


final readonly class FeedEntityExistenceDto
{
    public function __construct(
        public string $entityType,
        public string $entityId,
        public bool $exists,
    ) {}
}
