<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Calendar\Contracts;

use FlexChassis\Kernel\Database\InTransactionPort;
use Illuminate\Database\Connection;

#[InTransactionPort('Persist CRM meeting state after locking the calendar event.')]
interface MeetingActivityStore
{
    public function dealFacts(Connection $db, string $id, bool $lock = false): ?array;

    public function linkedDeal(Connection $db, string $activity): ?string;

    public function sync(Connection $db, string $company, string $actor, object $event, ?string $deal, bool $allowDetails): string;
}
