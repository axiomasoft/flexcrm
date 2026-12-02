<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Audit\Application\Dto;


final readonly class RecordAuditEventInput
{
    public function __construct(
        public string $cell,
        public string $eventName,
        public string $entityType,
        public string $entityId,
        public string $payloadJson,
    ) {}
}
