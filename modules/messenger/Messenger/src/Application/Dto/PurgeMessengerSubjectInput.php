<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Messenger\Application\Dto;


final readonly class PurgeMessengerSubjectInput
{
    public function __construct(
        public string $erasureJobId,
        public string $subjectId,
        public string $subjectType,
        public string $erasureMode,
        public bool $filesTerminal = false,
    ) {}
}
