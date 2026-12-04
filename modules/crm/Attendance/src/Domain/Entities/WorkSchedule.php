<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Attendance\Domain\Entities;

use FlexCrm\Modules\Attendance\Domain\ValueObjects\WorkMinutes;

/**
 * Employee work schedule definition (`attendance.work_schedules`) bound to an opaque
 * `work_calendar_id` owned by `Calendar`.
 */
final readonly class WorkSchedule
{
    /**
     * @param array<string, mixed> $pattern
     */
    public function __construct(
        public string $id,
        public string $companyId,
        public string $workCalendarId,
        public string $title,
        public WorkMinutes $weeklyMinutes,
        public array $pattern = [],
        public int $dailyDefaultMinutes = 480,
    ) {}
}
