<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Tasks\Infrastructure\Persistence\Repositories;

use DateTimeImmutable;
use FlexCrm\Modules\Tasks\Application\Task\Ports\TaskDeadlineRepository;
use FlexCrm\Modules\Tasks\Domain\Task\TaskSnapshot;
use Illuminate\Database\ConnectionInterface;
use LogicException;

final class PgTaskDeadlineRepository implements TaskDeadlineRepository
{
    public function lockTask(object $db, string $company, string $id): ?TaskSnapshot
    {
        if (!$db instanceof ConnectionInterface) {
            throw new LogicException('Expected ConnectionInterface.');
        }
        $row = $db->table('tasks.tsk_tasks')->where('company_id', $company)->where('id', $id)->whereNull('deleted_at')->lockForUpdate()->first([
            'id', 'company_id', 'author_id', 'assignee_id', 'status', 'requires_acceptance', 'version', 'due_at', 'overdue_at',
        ]);

        return $row === null ? null : new TaskSnapshot(
            $row->id, $row->company_id, $row->author_id, $row->assignee_id, $row->status, $row->requires_acceptance,
            (int) $row->version, $row->due_at === null ? null : new DateTimeImmutable($row->due_at),
            $row->overdue_at === null ? null : new DateTimeImmutable($row->overdue_at),
        );
    }

    public function markOverdue(object $db, TaskSnapshot $task, DateTimeImmutable $at): void
    {
        if (!$db instanceof ConnectionInterface) {
            throw new LogicException('Expected ConnectionInterface.');
        }
        if ($db->table('tasks.tsk_tasks')->where('company_id', $task->companyId)->where('id', $task->id)
            ->whereNull('overdue_at')->update(['overdue_at' => $at->format('Y-m-d H:i:s.uP')]) !== 1) {
            throw new LogicException('Expected to mark one locked task overdue.');
        }
    }
}
