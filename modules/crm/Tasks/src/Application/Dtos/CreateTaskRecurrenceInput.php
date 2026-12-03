<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Tasks\Application\Dtos;

final readonly class CreateTaskRecurrenceInput
{
    public function __construct(
        public string $title,
        public string $rfc5545Rrule,
        public string $tzName,
        public string $wallTime,
        public string $anchorLocalDate,
        public string $catchupPolicy,
        public ?string $description = null,
        public ?string $projectId = null,
        public ?string $taskTypeId = null,
        public ?string $untilLocalDate = null,
    ) {}
}
