<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Calendar\Domain;

use PDOException;

final class ResourceBookingConflictMapper
{
    public function map(PDOException $exception): never
    {
        if (($exception->errorInfo[0] ?? (string) $exception->getCode()) === '23P01') {
            throw new CalendarProblem('cal.resource.slot_conflict', 409, 'The resource is unavailable for this slot.');
        }

        throw $exception;
    }
}
