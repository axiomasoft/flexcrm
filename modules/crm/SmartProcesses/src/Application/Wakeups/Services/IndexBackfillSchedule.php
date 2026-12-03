<?php

declare(strict_types=1);

namespace FlexCrm\Modules\SmartProcesses\Application\Wakeups\Services;

use DateTimeImmutable;
use FlexCrm\Modules\Tasks\Contracts\WakeupScheduler;
use FlexCrm\Modules\Tasks\Domain\Wakeup\WakeupSchedule;
use FlexCrm\Modules\Tasks\Domain\Wakeup\WakeupTypeRegistry;
use Illuminate\Database\ConnectionInterface;
use LogicException;

final readonly class IndexBackfillSchedule
{
    public function __construct(private WakeupScheduler $wakeups) {}

    public function schedule(ConnectionInterface $db, string $company, string $field, string $generation, ?string $after = null): void
    {
        $id = $this->wakeups->schedule($db, $company, new WakeupSchedule(
            WakeupTypeRegistry::IndexBackfill, "proc.index:$field:$generation:".($after ?? 'start'), 'proc.field', $field,
            new DateTimeImmutable(), (object) ['generation' => $generation, 'after' => $after],
        ));
        if ($id === '') {
            throw new LogicException('A persisted wakeup ID is required.');
        }
    }
}
