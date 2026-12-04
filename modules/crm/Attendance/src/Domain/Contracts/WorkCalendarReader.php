<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Attendance\Domain\Contracts;

use DateTimeImmutable;
use FlexCrm\Modules\Calendar\Domain\ValueObjects\ProductionDayClassification;
use FlexCrm\Sdk\Operations\OperationContext;

/**
 * Pure role contract for reading RF production calendar data from `Calendar`
 * (`Depth 3 -> Depth 4`, zero `Tasks` dependency).
 */
interface WorkCalendarReader
{
    /**
     * @return list<ProductionDayClassification>
     */
    #[\NoDiscard]
    public function resolveRange(
        DateTimeImmutable $fromDate,
        DateTimeImmutable $toDate,
        OperationContext $ctx,
        string $calendarCode = 'RU_FEDERAL',
    ): array;
}
