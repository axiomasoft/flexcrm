<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Tasks\Domain\Entities;

use FlexCrm\Modules\Tasks\Domain\ValueObjects\DurationSeconds;

/**
 * Member task KPI summary strictly in integer seconds and integer counters (0 `float`).
 */
final readonly class MemberKpiReport
{
    public function __construct(
        public string $companyId,
        public string $memberId,
        public string $periodFrom,
        public string $periodThrough,
        public int $assignedCount,
        public int $submittedCount,
        public int $completedCount,
        public int $onTimeCount,
        public int $overdueCount,
        public int $reworkCount,
        public DurationSeconds $plannedSeconds,
        public DurationSeconds $loggedSeconds,
    ) {}
}
