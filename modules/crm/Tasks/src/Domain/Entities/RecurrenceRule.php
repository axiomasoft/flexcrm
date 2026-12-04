<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Tasks\Domain\Entities;

/**
 * RFC 5545 RRULE recurrence rule bound to `creator_timezone` (`tasks.tsk_recurrence_rules`).
 */
final readonly class RecurrenceRule
{
    public function __construct(
        public string $id,
        public string $companyId,
        public string $authorUserId,
        public string $title,
        public string $rrule,
        public string $creatorTimezone,
        public string $wallTime = '09:00:00',
        public string $anchorLocalDate = '',
        public ?string $taskId = null,
        public ?string $projectId = null,
        public ?string $taskTypeId = null,
        public ?string $templateId = null,
        public ?string $description = null,
        public ?string $untilLocalDate = null,
        public ?string $materializedUntil = null,
        public string $catchupPolicy = 'skip_missed',
        public string $status = 'active',
        public int $version = 1,
    ) {}
}
