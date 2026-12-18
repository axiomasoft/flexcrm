<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Tasks\Infrastructure\Persistence\Repositories;

use DateTimeImmutable;
use FlexChassis\Kernel\Database\ScopedDatabasePort;
use FlexChassis\Kernel\Identifiers\UuidV7;
use FlexChassis\Wire\WireError;
use FlexCrm\Modules\Tasks\Application\TimeLog\Ports\TimerRepository;
use FlexCrm\Modules\Tasks\Domain\TimeLog\ActiveTimer;
use FlexCrm\Modules\Tasks\Infrastructure\Persistence\TaskTable;
use LogicException;

final readonly class PgTimerRepository implements TimerRepository
{
    public function __construct(private ScopedDatabasePort $db) {}

    public function lockUser(string $company, string $user): void
    {
        $db = $this->db->connection();
        if ($db->transactionLevel() < 1) {
            throw new LogicException('A user timer lock requires an active transaction.');
        }
        $db->selectOne('SELECT pg_catalog.pg_advisory_xact_lock(pg_catalog.hashtextextended(?, 0))',
            ['tasks.timer:'.$company.':'.$user], false);
    }

    public function active(string $company, string $user): ?ActiveTimer
    {
        $db = $this->db->connection();
        $row = $db->table(TaskTable::Timers->qualified($db))->where('company_id', $company)->where('user_id', $user)
            ->whereNull('stopped_at')->lockForUpdate()->first();

        return $row === null ? null : new ActiveTimer($row->id, $row->task_id, $row->user_id, new DateTimeImmutable($row->started_at));
    }

    public function start(string $company, string $task, string $user, DateTimeImmutable $at): ActiveTimer
    {
        $db = $this->db->connection();
        $table = TaskTable::Timers->qualified($db);
        $row = $db->selectOne(<<<SQL
            INSERT INTO $table (company_id, task_id, user_id, started_at)
            VALUES (?, ?, ?, ?) ON CONFLICT (company_id, user_id) WHERE stopped_at IS NULL
            DO NOTHING RETURNING id
            SQL, [$company, $task, $user, $at->format('Y-m-d H:i:s.uP')], false);
        if ($row === null) {
            throw new WireError('timer_already_running', 409, 'The actor already has an active timer.');
        }

        return new ActiveTimer($row->id, $task, $user, $at);
    }

    public function stopAndLog(string $company, ActiveTimer $timer, DateTimeImmutable $at, int $seconds): string
    {
        $db = $this->db->connection();
        $stopped = $at->format('Y-m-d H:i:s.uP');
        if ($db->table(TaskTable::Timers->qualified($db))->where('company_id', $company)->where('id', $timer->id)
            ->where('user_id', $timer->userId)->whereNull('stopped_at')->update(['stopped_at' => $stopped]) !== 1) {
            throw new WireError('tsk_timer_not_running', 409, 'The timer is no longer active.');
        }
        $id = UuidV7::generate();
        $db->table(TaskTable::TimeLogs->qualified($db))->insert([
            'id' => $id, 'company_id' => $company, 'task_id' => $timer->taskId, 'user_id' => $timer->userId,
            'timer_id' => $timer->id, 'started_at' => $timer->startedAt->format('Y-m-d H:i:s.uP'), 'stopped_at' => $stopped,
            'duration_seconds' => $seconds, 'source' => 'timer',
        ]);

        return $id;
    }
}
