<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Audit\Application\Dto;


final readonly class QueryAuditEventsOutput
{
    /**
     * @param list<AuditEventRecordDto> $items
     */
    public function __construct(
        public array $items,
        public ?string $nextCursor = null,
    ) {}
}
