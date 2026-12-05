<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Attendance\Domain\Contracts;

use DateTimeImmutable;
use FlexCrm\Modules\Attendance\Domain\Entities\AbsenceRequest;

/**
 * Pure role contract for `attendance.absence_requests`.
 */
interface AbsenceRequestRepository
{
    #[\NoDiscard]
    public function findById(string $companyId, string $absenceId, bool $forUpdate = false): ?AbsenceRequest;

    /**
     * @return list<AbsenceRequest>
     */
    #[\NoDiscard]
    public function listForEmployeeInRange(
        string $companyId,
        string $employeeMemberId,
        DateTimeImmutable $fromDate,
        DateTimeImmutable $toDate,
    ): array;

    /**
     * Company-scoped absences overlapping the range. One read for the T-13 page.
     *
     * @return list<AbsenceRequest>
     */
    #[\NoDiscard]
    public function listForCompanyInRange(
        string $companyId,
        DateTimeImmutable $fromDate,
        DateTimeImmutable $toDate,
    ): array;

    #[\NoDiscard]
    public function save(AbsenceRequest $absence): AbsenceRequest;
}
