<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Tasks\Domain\Template;

use DateTimeImmutable;

interface BusinessCalendarContract
{
    public function isBusinessDay(DateTimeImmutable $day): bool;
}
