<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Attendance\Application\Services;

use Closure;
use DateTimeImmutable;
use DateTimeZone;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Problem\ProblemCategory;
use FlexCrm\Modules\Attendance\Domain\Entities\AbsenceRequest;
use FlexCrm\Modules\Attendance\Domain\ValueObjects\WorkMinutes;
use FlexCrm\Modules\Calendar\Domain\ValueObjects\ProductionDayClassification;
use FlexCrm\Sdk\Operations\OperationContext;

/**
 * Enforces mandatory Labor Code of the Russian Federation (ТК РФ) rules:
 * - Part 1, Art. 95 TK RF: -60 minutes (`-1h`) on pre-holiday working days.
 * - Art. 120 TK RF: non-working holidays inside annual paid vacation (`ОТ`) are excluded
 *   from vacation day counts and marked `В/26`.
 * - Tariff entitlement + personal `AppSeat` fail-closed guard (`app:attendance`).
 */
final readonly class TkRfHolidayRuleService
{
    /**
     * Fails closed with 403 `entitlements.seat_required` when `app:attendance` or personal `AppSeat` is missing.
     *
     * @param (Closure(OperationContext): bool)|null $seatVerifier
     */
    public static function assertAttendanceSeat(OperationContext $ctx, ?Closure $seatVerifier = null): void
    {
        if (! $ctx->hasLicensedAppSlot('app:attendance')) {
            throw new DomainProblem(
                category: ProblemCategory::EntitlementRequired,
                errorCode: 'entitlements.seat_required',
                detail: 'Active app:attendance license and personal AppSeat are required.',
                context: ['slot_key' => 'app:attendance'],
                httpStatusOverride: 403,
                legacyCode: 'app_seat_required',
            );
        }

        if ($seatVerifier !== null && ! ($seatVerifier)($ctx)) {
            throw new DomainProblem(
                category: ProblemCategory::EntitlementRequired,
                errorCode: 'entitlements.seat_required',
                detail: 'Actor does not hold an active personal AppSeat for app:attendance.',
                context: ['slot_key' => 'app:attendance'],
                httpStatusOverride: 403,
                legacyCode: 'app_seat_required',
            );
        }
    }

    /**
     * Part 1, Art. 95 TK RF: reduce scheduled shift by 60 integer minutes on pre-holiday workdays.
     */
    #[\NoDiscard]
    public function applyPreHolidayReduction(WorkMinutes $planned, bool $isPreHoliday): WorkMinutes
    {
        return $planned->applyPreHolidayReduction($isPreHoliday);
    }

    /**
     * Art. 120 TK RF: holidays within an `ОТ` vacation are excluded from vacation consumption
     * and marked as `В/26` in the T-13 grid.
     *
     * @param list<ProductionDayClassification> $calendarDays
     * @return array{vacation_days: int, excluded_holiday_days: int, day_codes: array<string, string>}
     */
    #[\NoDiscard]
    public function splitVacationOverHolidays(
        DateTimeImmutable $startsOn,
        DateTimeImmutable $endsOnExclusive,
        array $calendarDays,
    ): array {
        $holidaySet = [];
        foreach ($calendarDays as $day) {
            if ($day->isHoliday()) {
                $holidaySet[$day->dateYmd] = true;
            }
        }

        $utc = new DateTimeZone('UTC');
        $cursor = new DateTimeImmutable($startsOn->format('Y-m-d'), $utc);
        $end = new DateTimeImmutable($endsOnExclusive->format('Y-m-d'), $utc);

        $vacationDays = 0;
        $excludedHolidays = 0;
        $dayCodes = [];

        while ($cursor < $end) {
            $ymd = $cursor->format('Y-m-d');
            if (isset($holidaySet[$ymd])) {
                $dayCodes[$ymd] = AbsenceRequest::CODE_HOLIDAY_IN_VACATION;
                ++$excludedHolidays;
            } else {
                $dayCodes[$ymd] = AbsenceRequest::CODE_VACATION;
                ++$vacationDays;
            }
            $cursor = $cursor->modify('+1 day');
        }

        return [
            'vacation_days' => $vacationDays,
            'excluded_holiday_days' => $excludedHolidays,
            'day_codes' => $dayCodes,
        ];
    }
}
