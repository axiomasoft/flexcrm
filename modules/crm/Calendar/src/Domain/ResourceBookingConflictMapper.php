<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Calendar\Domain;

use FlexChassis\Kernel\Problem\DomainProblem;
use FlexCrm\Modules\Calendar\Domain\Problems\CalendarProblems;
use PDOException;

final class ResourceBookingConflictMapper
{
    public function map(PDOException $exception): never
    {
        if (($exception->errorInfo[0] ?? (string) $exception->getCode()) === '23P01') {
            throw CalendarProblems::fromCode('cal.resource.slot_conflict', 409, 'The resource is unavailable for this slot.');
        }

        throw $exception;
    }
}
