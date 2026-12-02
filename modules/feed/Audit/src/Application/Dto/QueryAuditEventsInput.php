<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Audit\Application\Dto;


final readonly class QueryAuditEventsInput
{
    public function __construct(
        public ?string $entityType = null,
        public ?string $entityId = null,
        public ?string $eventName = null,
        public ?string $cursor = null,
        public int $limit = 50,
    ) {}
}
