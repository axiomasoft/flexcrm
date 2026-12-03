<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Tasks\Contracts;

use Illuminate\Database\ConnectionInterface;

interface WakeupScheduler
{
    /** Enqueue within the caller's company-scoped runtime transaction. */
    public function schedule(ConnectionInterface $db, string $companyId, WakeupSchedule $wakeup): string;

    public function cancel(ConnectionInterface $db, string $companyId, WakeupTypeRegistry $type, string $dedupeKey): ?string;
}
