<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Audit\Application\Dto;


final readonly class AuditEventRecordDto
{
    public function __construct(
        public string $eventId,
        public string $eventName,
        public string $entityType,
        public string $entityId,
        public string $createdAt,
        public string $leafHash,
    ) {}
}
