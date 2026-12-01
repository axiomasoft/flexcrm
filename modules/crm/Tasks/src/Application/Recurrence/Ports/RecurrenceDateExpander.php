<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Tasks\Application\Recurrence\Ports;

use DateTimeImmutable;
use FlexCrm\Modules\Tasks\Domain\Recurrence\FloatingRecurrence;

interface RecurrenceDateExpander
{
    public function validate(FloatingRecurrence $rule): void;

    /** @return iterable<DateTimeImmutable> UTC midnights */
    public function dates(FloatingRecurrence $rule): iterable;
}
