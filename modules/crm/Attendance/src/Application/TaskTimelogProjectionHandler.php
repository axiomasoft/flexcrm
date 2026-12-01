<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Attendance\Application;

use Illuminate\Database\Connection;
use InvalidArgumentException;

final class TaskTimelogProjectionHandler
{
    public function handle(Connection $db, string $company, array $payload): void
    {
        if ($db->transactionLevel() === 0 || ($payload['company_id'] ?? null) !== $company
            || !is_int($payload['duration_seconds'] ?? null) || $payload['duration_seconds'] < 0) {
            throw new InvalidArgumentException('Invalid task timelog projection.');
        }
        $db->table('office_ops.att_task_timelog_summaries')->insertOrIgnore([
            'company_id' => $company, 'timelog_id' => $payload['time_log_id'], 'task_id' => $payload['task_id'],
            'user_id' => $payload['user_id'], 'logged_seconds' => $payload['duration_seconds'],
            'logged_at' => $payload['stopped_at'],
        ]);
    }
}
