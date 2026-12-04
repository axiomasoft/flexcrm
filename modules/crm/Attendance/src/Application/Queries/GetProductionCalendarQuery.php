<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Attendance\Application\Queries;

use Closure;
use DateTimeImmutable;
use DateTimeZone;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Problem\ProblemCategory;
use FlexCrm\Modules\Attendance\Application\Services\TkRfHolidayRuleService;
use FlexCrm\Modules\Attendance\Domain\Contracts\WorkCalendarReader;
use FlexCrm\Modules\Calendar\Domain\ValueObjects\ProductionDayClassification;
use FlexCrm\Sdk\Attributes\ExposeMcp;
use FlexCrm\Sdk\Attributes\ExposeRest;
use FlexCrm\Sdk\Attributes\ExposeWire;
use FlexCrm\Sdk\Attributes\FromQuery;
use FlexCrm\Sdk\Attributes\HitlPolicy;
use FlexCrm\Sdk\Attributes\HttpMethod;
use FlexCrm\Sdk\Attributes\IdempotencyPolicy;
use FlexCrm\Sdk\Attributes\Operation;
use FlexCrm\Sdk\Attributes\RequiresEntitlement;
use FlexCrm\Sdk\Attributes\RequiresPermission;
use FlexCrm\Sdk\Operations\OperationContext;

final readonly class GetProductionCalendarInput
{
    public function __construct(
        #[FromQuery('fromDate')]
        public string $fromDate,
        #[FromQuery('toDate')]
        public string $toDate,
        #[FromQuery('calendarCode')]
        public string $calendarCode = 'RU_FEDERAL',
    ) {}
}

final readonly class GetProductionCalendarOutput
{
    /**
     * @param list<ProductionDayClassification> $days
     */
    public function __construct(
        public string $calendarCode,
        public int $workingDays,
        public int $nonWorkingDays,
        public int $preHolidayShortDays,
        public int $totalWorkMinutes,
        public array $days,
    ) {}
}

#[Operation(
    id: 'attendance.calendars.get_production',
    mutation: false,
    idempotency: IdempotencyPolicy::NONE,
    hitl: HitlPolicy::NONE,
    summary: 'Read RF production calendar working days and pre-holiday reductions from Calendar',
)]
#[ExposeRest(method: HttpMethod::GET, path: '/api/v1/attendance/production-calendar')]
#[ExposeWire(path: '/internal/v1/attendance/calendars/get-production', allowedCallers: ['crm', 'ai'], mutation: false)]
#[ExposeMcp(
    name: 'attendance_get_production_calendar',
    description: 'Read Russian Federation production calendar days and integer work minutes for a date range.',
    readOnlyHint: true,
    destructiveHint: false,
    idempotentHint: true,
)]
#[RequiresEntitlement(appSlot: 'app:attendance', featureKey: 'attendance.core.enabled', requiresUserSeat: true)]
#[RequiresPermission('attendance.calendar.view')]
final readonly class GetProductionCalendarQuery
{
    /**
     * @param (Closure(OperationContext): bool)|null $seatVerifier
     */
    public function __construct(
        private WorkCalendarReader $calendarReader,
        private ?Closure $seatVerifier = null,
    ) {}

    #[\NoDiscard]
    public function execute(GetProductionCalendarInput $in, OperationContext $ctx): GetProductionCalendarOutput
    {
        TkRfHolidayRuleService::assertAttendanceSeat($ctx, $this->seatVerifier);

        $utc = new DateTimeZone('UTC');
        $from = DateTimeImmutable::createFromFormat('!Y-m-d', $in->fromDate, $utc);
        $to = DateTimeImmutable::createFromFormat('!Y-m-d', $in->toDate, $utc);
        if ($from === false || $to === false || $from > $to) {
            throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'attendance.invalid_date_range',
                detail: 'fromDate and toDate must be valid YYYY-MM-DD dates with fromDate <= toDate.',
            );
        }

        $days = $this->calendarReader->resolveRange($from, $to, $ctx, $in->calendarCode);
        $working = 0;
        $nonWorking = 0;
        $preHoliday = 0;
        $totalMinutes = 0;
        foreach ($days as $day) {
            if ($day->isWorkingDay()) {
                ++$working;
                $totalMinutes += $day->workMinutes;
                if ($day->isPreHoliday()) {
                    ++$preHoliday;
                }
            } else {
                ++$nonWorking;
            }
        }

        return new GetProductionCalendarOutput(
            calendarCode: $in->calendarCode,
            workingDays: $working,
            nonWorkingDays: $nonWorking,
            preHolidayShortDays: $preHoliday,
            totalWorkMinutes: $totalMinutes,
            days: $days,
        );
    }
}
