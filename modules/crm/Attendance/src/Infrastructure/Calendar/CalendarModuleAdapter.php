<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Attendance\Infrastructure\Calendar;

use DateTimeImmutable;
use FlexCrm\Modules\Attendance\Domain\Contracts\WorkCalendarReader;
use FlexCrm\Modules\Calendar\Application\Queries\ResolveProductionCalendarRangeInput;
use FlexCrm\Modules\Calendar\Application\Queries\ResolveProductionCalendarRangeQuery;
use FlexCrm\Modules\Calendar\Domain\ValueObjects\ProductionDayClassification;
use FlexCrm\Sdk\Operations\OperationContext;

/**
 * Depth 3 -> Depth 4 adapter consuming `Calendar`-owned RF production calendar
 * (`calendar.work_calendars` / `ResolveProductionCalendarRangeQuery`). Zero `Tasks` dependency.
 */
final readonly class CalendarModuleAdapter implements WorkCalendarReader
{
    public function __construct(
        private ResolveProductionCalendarRangeQuery $calendarQuery = new ResolveProductionCalendarRangeQuery(),
    ) {}

    /**
     * @return list<ProductionDayClassification>
     */
    public function resolveRange(
        DateTimeImmutable $fromDate,
        DateTimeImmutable $toDate,
        OperationContext $ctx,
        string $calendarCode = 'RU_FEDERAL',
    ): array {
        $result = $this->calendarQuery->execute(
            new ResolveProductionCalendarRangeInput(
                fromDate: $fromDate->format('Y-m-d'),
                toDate: $toDate->format('Y-m-d'),
                calendarCode: $calendarCode,
            ),
            $ctx,
        );

        return $result->days;
    }
}
