<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Attendance\Domain\Entities;

use DateTimeImmutable;

/**
 * Employee absence request (`attendance.absence_requests`) supporting TK RF art. 120 vacation
 * splitting and medical code FLS (`Б/19`, `Р/14`).
 */
final readonly class AbsenceRequest
{
    public const string CODE_VACATION = 'ОТ/09';

    public const string CODE_SICK_LEAVE = 'Б/19';

    public const string CODE_MATERNITY = 'Р/14';

    public const string CODE_HOLIDAY_IN_VACATION = 'В/26';

    public const array MEDICAL_CODES = [self::CODE_SICK_LEAVE, self::CODE_MATERNITY];

    public function __construct(
        public string $id,
        public string $companyId,
        public string $employeeMemberId,
        public string $kind,
        public string $t13Code,
        public DateTimeImmutable $startsOn,
        public DateTimeImmutable $endsOnExclusive,
        public string $status = 'requested',
        public ?string $reason = null,
        public int $version = 1,
    ) {}

    #[\NoDiscard]
    public function isMedical(): bool
    {
        return in_array($this->t13Code, self::MEDICAL_CODES, true)
            || in_array($this->kind, ['sick_leave', 'maternity'], true);
    }
}
