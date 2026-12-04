<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Attendance\Tests\Unit;

use DateTimeImmutable;
use DateTimeZone;
use FlexChassis\Kernel\Identifiers\UuidV7 as KernelUuidV7;
use FlexCrm\Modules\Attendance\Application\Services\DeviationTimesheetService;
use FlexCrm\Modules\Attendance\Application\Services\TkRfHolidayRuleService;
use FlexCrm\Modules\Attendance\Domain\Entities\AbsenceRequest;
use FlexCrm\Modules\Attendance\Domain\Entities\TimesheetRow;
use FlexCrm\Modules\Attendance\Domain\ValueObjects\T13FormColumns;
use FlexCrm\Modules\Attendance\Domain\ValueObjects\WorkMinutes;
use FlexCrm\Modules\Attendance\Infrastructure\Calendar\CalendarModuleAdapter;
use FlexCrm\Modules\Calendar\Domain\ValueObjects\ProductionDayClassification;
use FlexCrm\Sdk\Operations\OperationContext;
use FlexCrm\Sdk\ValueObjects\UuidV7;
use PHPUnit\Framework\TestCase;

require_once dirname(__DIR__, 5).'/packages/testing/tests/bootstrap.php';

final class TkRfHolidayRulesAndT13ColumnsTest extends TestCase
{
    public function test_tk_rf_art95_reduces_preholiday_shift_by_60_integer_minutes(): void
    {
        $rules = new TkRfHolidayRuleService();
        $standard = WorkMinutes::fromHoursAndMinutes(8, 0);

        $shortened = $rules->applyPreHolidayReduction($standard, true);
        $unchanged = $rules->applyPreHolidayReduction($standard, false);

        self::assertSame(420, $shortened->minutes);
        self::assertSame(480, $unchanged->minutes);
        self::assertSame('7:00', $shortened->formatHoursMinutes());
    }

    public function test_tk_rf_art120_excludes_holidays_inside_vacation_ot_as_v26(): void
    {
        $rules = new TkRfHolidayRuleService();
        $adapter = new CalendarModuleAdapter();
        $utc = new DateTimeZone('UTC');

        // May 2026: 2026-05-01 and 2026-05-09 are federal holidays
        $calDays = $adapter->resolveRange(
            new DateTimeImmutable('2026-05-01', $utc),
            new DateTimeImmutable('2026-05-14', $utc),
            $this->makeContext(),
        );

        $split = $rules->splitVacationOverHolidays(
            startsOn: new DateTimeImmutable('2026-05-01', $utc),
            endsOnExclusive: new DateTimeImmutable('2026-05-15', $utc),
            calendarDays: $calDays,
        );

        self::assertSame(12, $split['vacation_days']);
        self::assertSame(2, $split['excluded_holiday_days']);
        self::assertSame(AbsenceRequest::CODE_HOLIDAY_IN_VACATION, $split['day_codes']['2026-05-01']);
        self::assertSame(AbsenceRequest::CODE_HOLIDAY_IN_VACATION, $split['day_codes']['2026-05-09']);
        self::assertSame(AbsenceRequest::CODE_VACATION, $split['day_codes']['2026-05-04']);
    }

    public function test_deviation_service_builds_all_13_t13_columns_in_integer_minutes(): void
    {
        $service = new DeviationTimesheetService();
        $utc = new DateTimeZone('UTC');

        // Build April 2026 calendar days (2026-04-30 is shortened pre-holiday -1h)
        $calDays = (new CalendarModuleAdapter())->resolveRange(
            new DateTimeImmutable('2026-04-01', $utc),
            new DateTimeImmutable('2026-04-30', $utc),
            $this->makeContext(),
        );

        $row = new TimesheetRow(
            id: KernelUuidV7::generate(),
            companyId: '0194f3a0-1000-7000-8000-000000000002',
            periodId: KernelUuidV7::generate(),
            employeeMemberId: '0194f3a0-1000-7000-8000-000000000003',
            employeeFullName: 'Иванов Иван Иванович',
            employeePosition: 'Инженер',
            personnelNumber: 'TN-0042',
            workedMinutes: WorkMinutes::zero(),
        );

        $t13 = $service->computeEmployeeT13Columns(
            rowNumber: 1,
            row: $row,
            periodMonth: new DateTimeImmutable('2026-04-01', $utc),
            dailyStandardMinutes: 480,
            calendarDays: $calDays,
            absences: [],
            overrides: [],
            canViewMedicalCode: true,
        );

        self::assertInstanceOf(T13FormColumns::class, $t13);
        $map = $t13->toColumnsMap();
        for ($col = 1; $col <= 13; ++$col) {
            self::assertArrayHasKey($col, $map);
        }
        self::assertCount(15, $t13->col4FirstHalfCodes);
        self::assertCount(15, $t13->col5SecondHalfCodes);
        self::assertSame(22, $t13->col6TotalDaysHalf1And2);
        // April 2026: 21 standard 8h days + 1 pre-holiday 7h day (2026-04-30) = 175h = 10500 min
        self::assertSame(10_500, $t13->col7WorkedMinutesTotal);
        self::assertSame('TN-0042', $t13->col3PersonnelNumber);
        self::assertSame(ProductionDayClassification::PRE_HOLIDAY_SHORT, $calDays[29]->kind);
    }

    private function makeContext(): OperationContext
    {
        return new OperationContext(
            accountId: UuidV7::fromString('0194f3a0-1000-7000-8000-000000000001'),
            activeCompanyId: UuidV7::fromString('0194f3a0-1000-7000-8000-000000000002'),
            companyMode: 'company',
            visibleCompanyIds: ['0194f3a0-1000-7000-8000-000000000002'],
            actorUserId: UuidV7::fromString('0194f3a0-1000-7000-8000-000000000003'),
            activeRoleId: null,
            orgScopeLtree: 'root',
            licensedAppSlots: ['plan:base', 'app:attendance'],
            policyEpoch: 1,
            operationId: UuidV7::fromString(KernelUuidV7::generate()),
            idempotencyKey: null,
            traceparent: '00-aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa-bbbbbbbbbbbbbbbb-01',
            deadlineMonotonicNs: (int) hrtime(true) + 5_000_000_000,
            channel: 'in_process',
        );
    }
}
