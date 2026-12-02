<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Feed\Application\Dto;


final readonly class FeedEntitySummaryDto
{
    public function __construct(
        public string $entityType,
        public string $entityId,
        public string $title,
        public string $subtitle,
        public bool $visible,
    ) {}
}
