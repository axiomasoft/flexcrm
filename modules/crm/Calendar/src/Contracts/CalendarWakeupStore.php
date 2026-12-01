<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Calendar\Contracts;

use DateTimeImmutable;
use Illuminate\Database\Connection;

interface CalendarWakeupStore
{
    public function reminder(Connection $db, string $company, string $id, DateTimeImmutable $due): ?object;
}
