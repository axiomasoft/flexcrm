<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Tasks\Infrastructure\Persistence\Repositories;

use FlexChassis\Kernel\Database\ScopedDatabasePort;
use FlexCrm\Modules\Tasks\Application\Task\Ports\TaskParticipantRepository;
use Illuminate\Database\Query\Builder;

final readonly class PgTaskParticipantRepository implements TaskParticipantRepository
{
    public function __construct(private ScopedDatabasePort $db) {}

    public function countCoassignees(string $company, string $taskId): int
    {
        return $this->coassignees($company, $taskId)->count();
    }

    public function addCoassignee(string $company, string $taskId, string $user, string $actor): void
    {
        $this->coassignees($company, $taskId)->insert([
            'company_id' => $company, 'task_id' => $taskId, 'user_id' => $user, 'added_by' => $actor,
        ]);
    }

    public function removeCoassignee(string $company, string $taskId, string $user): bool
    {
        return $this->coassignees($company, $taskId)->where('user_id', $user)->delete() === 1;
    }

    public function setWatcher(string $company, string $taskId, string $user, bool $watching): void
    {
        $db = $this->db->connection();
        if ($watching) {
            $db->insert('INSERT INTO tasks.tsk_task_watchers (company_id, task_id, user_id)
                VALUES (?, ?, ?) ON CONFLICT (company_id, task_id, user_id) DO NOTHING', [$company, $taskId, $user]);

            return;
        }
        $db->table('tasks.tsk_task_watchers')->where('company_id', $company)->where('task_id', $taskId)->where('user_id', $user)->delete();
    }

    private function coassignees(string $company, string $taskId): Builder
    {
        return $this->db->connection()->table('tasks.tsk_task_coassignees')->where('company_id', $company)->where('task_id', $taskId);
    }
}
