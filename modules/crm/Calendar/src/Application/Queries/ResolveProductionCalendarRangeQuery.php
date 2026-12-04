<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Calendar\Application\Queries;

use DateTimeImmutable;
use DateTimeZone;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Problem\ProblemCategory;
use FlexCrm\Modules\Calendar\Domain\Contracts\WorkCalendarRepository;
use FlexCrm\Modules\Calendar\Domain\Problems\CalendarProblems;
use FlexCrm\Modules\Calendar\Domain\ValueObjects\ProductionDayClassification;
use FlexCrm\Modules\Calendar\Infrastructure\Persistence\Pg\PgWorkCalendarRepository;
use FlexCrm\Sdk\Attributes\HitlPolicy;
use FlexCrm\Sdk\Attributes\IdempotencyPolicy;
use FlexCrm\Sdk\Attributes\Operation;
use FlexCrm\Sdk\Attributes\RequiresEntitlement;
use FlexCrm\Sdk\Attributes\RequiresPermission;
use FlexCrm\Sdk\Operations\OperationContext;

final readonly class ResolveProductionCalendarRangeInput
{
    public function __construct(
        public string $fromDate,
        public string $toDate,
        public string $calendarCode = 'RU_FEDERAL',
    ) {}
}

final readonly class ResolveProductionCalendarRangeOutput
{
    /**
     * @param list<ProductionDayClassification> $days
     */
    public function __construct(
        public string $calendarCode,
        public int $workingDays,
        public int $weekendAndHolidayDays,
        public int $preHolidayShortDays,
        public int $totalWorkMinutes,
        public int $totalWorkHours,
        public array $days,
    ) {}
}

/**
 * Internal read contract consumed by `Tasks` and `Attendance` (Depth 3 -> Depth 4, acyclic DAG).
 */
#[Operation(
    id: 'calendar.work_calendars.resolve_range',
    mutation: false,
    idempotency: IdempotencyPolicy::NONE,
    hitl: HitlPolicy::NONE,
    summary: 'Resolve Russian Federation production calendar classifications for a date range',
)]
#[RequiresEntitlement(appSlot: 'plan:base', featureKey: 'calendar.core.enabled')]
#[RequiresPermission('calendar.calendar.view')]
final readonly class ResolveProductionCalendarRangeQuery
{
    public function __construct(
        private WorkCalendarRepository $workCalendars = new PgWorkCalendarRepository(),
    ) {}

    #[\NoDiscard]
    public function execute(
        ResolveProductionCalendarRangeInput $in,
        OperationContext $ctx,
    ): ResolveProductionCalendarRangeOutput {
        $companyId = $ctx->activeCompanyId?->value ?? throw new DomainProblem(
            category: ProblemCategory::Authorization,
            errorCode: 'calendar.active_company_required',
            detail: 'Resolving production calendar requires an active company.',
        );

        $utc = new DateTimeZone('UTC');
        try {
            $from = new DateTimeImmutable($in->fromDate, $utc);
            $to = new DateTimeImmutable($in->toDate, $utc);
        } catch (\Throwable) {
            throw CalendarProblems::invalid('Invalid date range for ResolveProductionCalendarRangeQuery.');
        }

        if ($from > $to) {
            throw CalendarProblems::invalid('fromDate must be <= toDate.');
        }

        $exceptions = $this->workCalendars->listExceptionsInRange($companyId, $in->calendarCode, $from, $to);
        $overrideByDate = [];
        foreach ($exceptions as $exc) {
            $overrideByDate[$exc->exceptionOn->format('Y-m-d')] = $exc;
        }

        $days = [];
        $workingDays = 0;
        $weekendAndHolidayDays = 0;
        $preHolidayShortDays = 0;
        $totalWorkMinutes = 0;

        $cursor = $from;
        while ($cursor <= $to) {
            $ymd = $cursor->format('Y-m-d');
            if (isset($overrideByDate[$ymd])) {
                $exc = $overrideByDate[$ymd];
                $kind = match ($exc->dayKind) {
                    'shortened_preholiday' => ProductionDayClassification::PRE_HOLIDAY_SHORT,
                    'weekend_transfer_workday' => ProductionDayClassification::WEEKEND_TRANSFER_WORKDAY,
                    'regional_holiday' => ProductionDayClassification::REGIONAL_HOLIDAY,
                    default => ProductionDayClassification::HOLIDAY,
                };
                $classification = new ProductionDayClassification(
                    dateYmd: $ymd,
                    kind: $kind,
                    workMinutes: $exc->workMinutes,
                    preHoliday: $kind === ProductionDayClassification::PRE_HOLIDAY_SHORT,
                );
            } else {
                $classification = PgWorkCalendarRepository::classifyFederalDate($cursor);
            }

            if ($classification->isWorkingDay()) {
                ++$workingDays;
                $totalWorkMinutes += $classification->workMinutes;
                if ($classification->isPreHoliday()) {
                    ++$preHolidayShortDays;
                }
            } else {
                ++$weekendAndHolidayDays;
            }

            $days[] = $classification;
            $cursor = $cursor->modify('+1 day');
        }

        return new ResolveProductionCalendarRangeOutput(
            calendarCode: $in->calendarCode,
            workingDays: $workingDays,
            weekendAndHolidayDays: $weekendAndHolidayDays,
            preHolidayShortDays: $preHolidayShortDays,
            totalWorkMinutes: $totalWorkMinutes,
            totalWorkHours: intdiv($totalWorkMinutes, 60),
            days: $days,
        );
    }
}
