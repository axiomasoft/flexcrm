<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Audit\Application\Dto;


final readonly class RecordAuditEventOutput
{
    public function __construct(
        public string $eventId,
        public string $recordedAt,
    ) {}
}
