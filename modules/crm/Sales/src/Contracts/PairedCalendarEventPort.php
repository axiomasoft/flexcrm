<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Sales\Contracts;

use FlexChassis\Kernel\Database\InTransactionPort;
use Illuminate\Database\Connection;

#[InTransactionPort('Serialize the calendar event before locking its paired CRM activity.')]
interface PairedCalendarEventPort
{
    public function lockForActivity(Connection $db, string $company, string $eventId, string $activityId): object;

    /** Return the activity fields that must be written with the synchronized event. */
    public function applyActivityEdit(Connection $db, object $event, array $changes, bool $archive): array;
}
