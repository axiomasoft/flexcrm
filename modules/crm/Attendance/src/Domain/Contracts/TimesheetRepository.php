<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Attendance\Domain\Contracts;

use DateTimeImmutable;
use FlexCrm\Modules\Attendance\Domain\Entities\TimesheetPeriod;
use FlexCrm\Modules\Attendance\Domain\Entities\TimesheetRow;

/**
 * Pure role contract for `attendance.timesheet_periods` and `attendance.timesheet_rows`.
 */
interface TimesheetRepository
{
    #[\NoDiscard]
    public function findOrCreatePeriod(string $companyId, DateTimeImmutable $periodMonth, bool $forUpdate = false): TimesheetPeriod;

    /**
     * @return list<TimesheetRow>
     */
    #[\NoDiscard]
    public function listRowsForPeriod(string $companyId, string $periodId): array;

    #[\NoDiscard]
    public function findRowForEmployee(string $companyId, string $periodId, string $employeeMemberId): ?TimesheetRow;

    #[\NoDiscard]
    public function upsertRow(TimesheetRow $row): TimesheetRow;

    #[\NoDiscard]
    public function lockPeriod(string $companyId, string $periodId, DateTimeImmutable $lockedAt): TimesheetPeriod;

    #[\NoDiscard]
    public function markExported(string $companyId, string $periodId, string $t13NodeId): TimesheetPeriod;
}
