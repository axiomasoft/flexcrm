<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Tasks\Application\Task\Services;

use DateTimeImmutable;
use FlexChassis\Kernel\Database\ScopedDatabasePort;
use FlexCrm\Modules\Tasks\Contracts\WakeupScheduler;
use FlexCrm\Modules\Tasks\Domain\Task\TaskSnapshot;
use FlexCrm\Modules\Tasks\Domain\Wakeup\WakeupSchedule;
use FlexCrm\Modules\Tasks\Domain\Wakeup\WakeupTypeRegistry;

final readonly class ScheduleTaskDeadlines
{
    public function __construct(private ScopedDatabasePort $db, private WakeupScheduler $wakeups) {}

    public function schedule(TaskSnapshot $task, DateTimeImmutable $now): void
    {
        if ($task->dueAt === null || $task->isClosed()) {
            return;
        }

        $due = $task->dueAt;
        if ($due > $now) {
            $this->enqueue($task, WakeupTypeRegistry::DueReminder, max($now, $due->modify('-1 hour')), $due);
        }
        $this->enqueue($task, WakeupTypeRegistry::OverdueEscalation, max($now, $due), $due);
    }

    private function enqueue(TaskSnapshot $task, WakeupTypeRegistry $type, DateTimeImmutable $wakeAt, DateTimeImmutable $due): void
    {
        $this->wakeups->schedule($this->db->connection(), $task->companyId, new WakeupSchedule(
            $type, $task->id.':'.$due->format('U.u'), 'tsk.task', $task->id, $wakeAt,
            (object) ['task_due_at' => $due->format('Y-m-d\TH:i:s.uP')],
        ));
    }
}
