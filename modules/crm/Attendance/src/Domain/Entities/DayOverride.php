<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Attendance\Domain\Entities;

use DateTimeImmutable;
use FlexCrm\Modules\Attendance\Domain\ValueObjects\WorkMinutes;

/**
 * Manual deviation / day override (`attendance.day_overrides`).
 */
final readonly class DayOverride
{
    public function __construct(
        public string $id,
        public string $companyId,
        public string $employeeMemberId,
        public DateTimeImmutable $workDate,
        public string $t13Code,
        public WorkMinutes $workedMinutes,
        public ?string $note = null,
    ) {}
}
