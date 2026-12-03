<?php

declare(strict_types=1);

namespace FlexCrm\Modules\SmartProcesses\Application\Queries;

final readonly class GetSmartRecordCardInput
{
    public function __construct(
        public string $typeSlug,
        public string $recordId,
        public bool $guestMode = false,
    ) {}
}
