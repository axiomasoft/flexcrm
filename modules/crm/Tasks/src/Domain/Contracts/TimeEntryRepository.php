<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Tasks\Domain\Contracts;

use FlexCrm\Modules\Tasks\Domain\Entities\TimeEntry;

/**
 * Pure role contract for task time logs strictly in integer seconds (`tasks.tsk_time_logs`).
 */
interface TimeEntryRepository
{
    #[\NoDiscard]
    public function recordEntry(TimeEntry $entry): TimeEntry;

    /**
     * @return list<TimeEntry>
     */
    #[\NoDiscard]
    public function listByTask(string $companyId, string $taskId): array;
}
