<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Calendar\Contracts;

use FlexChassis\Kernel\Database\InTransactionPort;
use Illuminate\Database\Connection;

#[InTransactionPort('Serialize the calendar event and linked CRM activity in the tenant transaction.')]
interface MeetingPairPort
{
    public function lock(Connection $db, string $eventId): object;

    public function link(Connection $db, string $company, string $eventId, string $activityId): void;
}
