<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Calendar\Contracts;

use DateTimeImmutable;
use Illuminate\Database\Connection;

interface CalendarWakeupStore
{
    public function configureReminders(Connection $db, object $event, string $user, array $offsets): void;

    public function reminders(Connection $db, object $event): array;

    public function setReminderDue(Connection $db, object $reminder, ?DateTimeImmutable $due, ?string $wakeup): void;

    public function reminder(Connection $db, string $company, string $id, DateTimeImmutable $due): ?object;
}
