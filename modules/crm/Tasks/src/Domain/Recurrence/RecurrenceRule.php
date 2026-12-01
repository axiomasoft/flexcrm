<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Tasks\Domain\Recurrence;

use DateTimeImmutable;

final readonly class RecurrenceRule
{
    public function __construct(
        public string $id,
        public string $companyId,
        public string $authorId,
        public ?string $projectId,
        public ?string $taskTypeId,
        public string $title,
        public ?string $description,
        public FloatingRecurrence $schedule,
        public string $catchupPolicy,
        public string $status,
        public int $version,
        public int $windowDays,
        public ?DateTimeImmutable $materializedUntil,
    ) {}
}
