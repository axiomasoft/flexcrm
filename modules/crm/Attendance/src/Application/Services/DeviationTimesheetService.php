<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Attendance\Application\Services;

use DateTimeImmutable;
use DateTimeZone;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Problem\ProblemCategory;
use FlexCrm\Modules\Attendance\Domain\Entities\AbsenceRequest;
use FlexCrm\Modules\Attendance\Domain\Entities\DayOverride;
use FlexCrm\Modules\Attendance\Domain\Entities\TimesheetRow;
use FlexCrm\Modules\Attendance\Domain\ValueObjects\T13FormColumns;
use FlexCrm\Modules\Attendance\Domain\ValueObjects\WorkMinutes;
use FlexCrm\Modules\Calendar\Domain\ValueObjects\ProductionDayClassification;

/**
 * Computes deviation-based monthly timesheets and Form № Т-13 columns 1..13 in whole integer minutes,
 * enforcing 4-contour FLS (`attendance.absence.view_medical_code`) over medical codes `Б/19` and `Р/14`.
 */
final readonly class DeviationTimesheetService
{
    public const string MEDICAL_FLS_PERMISSION = 'attendance.absence.view_medical_code';

    public const string MASKED_PLACEHOLDER = '***';

    public function __construct(
        private TkRfHolidayRuleService $tkRfRules = new TkRfHolidayRuleService(),
    ) {}

    /**
     * Anti-oracle guard: rejects filtering or sorting by FLS-protected medical codes (`Б/19`, `Р/14`)
     * when the principal lacks `attendance.absence.view_medical_code`.
     */
    public function assertFilterAndSortAllowed(
        ?string $filterCode,
        ?string $sortBy,
        bool $canViewMedicalCode,
    ): void {
        if ($canViewMedicalCode) {
            return;
        }

        if ($filterCode !== null && ($this->isMedicalCode($filterCode) || trim($filterCode) === self::MASKED_PLACEHOLDER)) {
            throw new DomainProblem(
                category: ProblemCategory::Authorization,
                errorCode: 'attendance.fls_filter_forbidden',
                detail: 'Filtering by protected medical absence code requires attendance.absence.view_medical_code.',
                httpStatusOverride: 403,
            );
        }

        if ($sortBy !== null && in_array(strtolower(trim($sortBy)), ['medical_code', 'absence_code', 'sick_leave'], true)) {
            throw new DomainProblem(
                category: ProblemCategory::Authorization,
                errorCode: 'attendance.fls_filter_forbidden',
                detail: 'Sorting by protected medical absence code requires attendance.absence.view_medical_code.',
                httpStatusOverride: 403,
            );
        }
    }

    /**
     * @param list<array{date: string, code: string, minutes: int}> $absenceCodes
     * @return array{codes: list<array{date: string, code: string, minutes: int}>, masked_fields: list<string>}
     */
    #[\NoDiscard]
    public function maskAbsenceCodesForFls(array $absenceCodes, bool $canViewMedicalCode): array
    {
        if ($canViewMedicalCode) {
            return ['codes' => $absenceCodes, 'masked_fields' => []];
        }

        $maskedAny = false;
        $out = [];
        foreach ($absenceCodes as $entry) {
            $code = (string) $entry['code'];
            if ($this->isMedicalCode($code)) {
                $maskedAny = true;
                $entry['code'] = self::MASKED_PLACEHOLDER;
            }
            $out[] = $entry;
        }

        return [
            'codes' => $out,
            'masked_fields' => $maskedAny ? ['absence_codes', 'medical_code'] : [],
        ];
    }

    /**
     * @param list<ProductionDayClassification> $calendarDays
     * @param list<AbsenceRequest> $absences
     * @param list<DayOverride> $overrides
     */
    #[\NoDiscard]
    public function computeEmployeeT13Columns(
        int $rowNumber,
        TimesheetRow $row,
        DateTimeImmutable $periodMonth,
        int $dailyStandardMinutes,
        array $calendarDays,
        array $absences,
        array $overrides,
        bool $canViewMedicalCode,
        string $paymentTypeCode = '2000',
        string $costAccount = '20',
    ): T13FormColumns {
        $utc = new DateTimeZone('UTC');
        $monthStart = new DateTimeImmutable($periodMonth->format('Y-m-01'), $utc);
        $daysInMonth = (int) $monthStart->format('t');

        $calByDate = [];
        foreach ($calendarDays as $c) {
            $calByDate[$c->dateYmd] = $c;
        }

        $overrideByDate = [];
        foreach ($overrides as $ov) {
            $overrideByDate[$ov->workDate->format('Y-m-d')] = $ov;
        }

        $absenceByDate = [];
        foreach ($absences as $abs) {
            if ($abs->status !== 'approved') {
                continue;
            }
            if ($abs->t13Code === AbsenceRequest::CODE_VACATION || $abs->kind === 'vacation') {
                $split = $this->tkRfRules->splitVacationOverHolidays($abs->startsOn, $abs->endsOnExclusive, $calendarDays);
                foreach ($split['day_codes'] as $ymd => $code) {
                    $absenceByDate[$ymd] = $code;
                }
            } else {
                $cur = new DateTimeImmutable($abs->startsOn->format('Y-m-d'), $utc);
                $end = new DateTimeImmutable($abs->endsOnExclusive->format('Y-m-d'), $utc);
                while ($cur < $end) {
                    $absenceByDate[$cur->format('Y-m-d')] = $abs->t13Code;
                    $cur = $cur->modify('+1 day');
                }
            }
        }

        $firstHalf = [];
        $secondHalf = [];
        $workedDays = 0;
        $workedMinutesTotal = WorkMinutes::zero();
        $absenceDays = 0;
        $absenceMinutesTotal = 0;
        $nonAttendanceDays = 0;
        $primaryAbsenceCode = '';
        $flsMasked = [];

        for ($day = 1; $day <= $daysInMonth; ++$day) {
            $ymd = sprintf('%s-%02d', $monthStart->format('Y-m'), $day);
            $cal = $calByDate[$ymd] ?? null;
            $isWorking = $cal?->isWorkingDay() ?? (((int) (new DateTimeImmutable($ymd, $utc))->format('N')) <= 5);
            $isPreHoliday = $cal?->isPreHoliday() ?? false;

            if (isset($overrideByDate[$ymd])) {
                $ov = $overrideByDate[$ymd];
                $code = $ov->t13Code;
                if (! $canViewMedicalCode && $this->isMedicalCode($code)) {
                    $code = self::MASKED_PLACEHOLDER;
                    $flsMasked['col4_col5_codes'] = true;
                    $flsMasked['medical_code'] = true;
                }
                if ($ov->workedMinutes->minutes > 0) {
                    ++$workedDays;
                    $workedMinutesTotal = $workedMinutesTotal->add($ov->workedMinutes);
                } else {
                    ++$nonAttendanceDays;
                }
            } elseif (isset($absenceByDate[$ymd])) {
                $code = $absenceByDate[$ymd];
                if (! $canViewMedicalCode && $this->isMedicalCode($code)) {
                    $code = self::MASKED_PLACEHOLDER;
                    $flsMasked['col10_absence_code'] = true;
                    $flsMasked['medical_code'] = true;
                }
                if ($code === AbsenceRequest::CODE_HOLIDAY_IN_VACATION) {
                    ++$nonAttendanceDays;
                } else {
                    ++$absenceDays;
                    $absenceMinutesTotal += $dailyStandardMinutes;
                    if ($primaryAbsenceCode === '') {
                        $primaryAbsenceCode = $code;
                    }
                }
            } elseif ($isWorking) {
                $planned = $this->tkRfRules->applyPreHolidayReduction(
                    WorkMinutes::fromInt($dailyStandardMinutes),
                    $isPreHoliday,
                );
                $code = 'Я/01';
                ++$workedDays;
                $workedMinutesTotal = $workedMinutesTotal->add($planned);
            } else {
                $code = 'В/26';
                ++$nonAttendanceDays;
            }

            if ($day <= 15) {
                $firstHalf[] = $code;
            } else {
                $secondHalf[] = $code;
            }
        }

        if ($row->workedMinutes->minutes > 0) {
            $workedMinutesTotal = $row->workedMinutes;
        }
        if ($row->workedDays > 0) {
            $workedDays = $row->workedDays;
        }

        if (! $canViewMedicalCode && $this->isMedicalCode($primaryAbsenceCode)) {
            $primaryAbsenceCode = self::MASKED_PLACEHOLDER;
            $flsMasked['col10_absence_code'] = true;
            $flsMasked['medical_code'] = true;
        }

        return new T13FormColumns(
            col1RowNumber: $rowNumber,
            col2EmployeeNameAndPosition: trim($row->employeeFullName.' — '.$row->employeePosition),
            col3PersonnelNumber: $row->personnelNumber,
            col4FirstHalfCodes: $firstHalf,
            col5SecondHalfCodes: $secondHalf,
            col6TotalDaysHalf1And2: $workedDays,
            col7WorkedMinutesTotal: $workedMinutesTotal->minutes,
            col8PaymentTypeCode: $paymentTypeCode,
            col9CostAccount: $costAccount,
            col10AbsenceReasonCode: $primaryAbsenceCode,
            col11AbsenceDaysCount: $absenceDays,
            col12AbsenceMinutesTotal: $absenceMinutesTotal,
            col13NonAttendanceDaysCount: $nonAttendanceDays,
            flsMaskedFields: array_keys($flsMasked),
        );
    }

    #[\NoDiscard]
    public function isMedicalCode(string $code): bool
    {
        $trimmed = trim($code);
        $normalized = function_exists('mb_strtoupper')
            ? mb_strtoupper($trimmed)
            : strtr(strtoupper($trimmed), ['б' => 'Б', 'р' => 'Р']);

        return in_array($normalized, ['Б/19', 'Р/14', 'Б', 'Р', '19', '14', 'SICK_LEAVE', 'MATERNITY'], true);
    }
}
