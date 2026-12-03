<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Sales\Infrastructure\Persistence\Repositories;

use FlexCrm\Modules\Sales\Application\Analytics\Ports\ActivityRollup;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexCrm\Modules\Sales\Domain\Problems\SalesProblems;
use Illuminate\Database\ConnectionInterface;

final class PgActivityRollups implements ActivityRollup
{
    public function refreshTargets(ConnectionInterface $db, string $company, array $targets): void
    {
        $targetsByKey = [];
        foreach ($targets as $target) {
            $targetsByKey[$target->type.':'.$target->id] = $target;
        }
        ksort($targetsByKey);
        foreach ($targetsByKey as $key => $target) {
            $lease = $db->selectOne(
                'SELECT pg_catalog.pg_try_advisory_xact_lock(pg_catalog.hashtextextended(?, 6055)) AS acquired',
                [$company.':'.$key], false,
            );
            if ($lease?->acquired !== true) {
                throw SalesProblems::fromCode('command_in_progress', 409, 'The activity rollup is being refreshed.', true);
            }
            $db->statement(<<<'SQL'
                INSERT INTO crm.crm_activity_rollups (
                    company_id, entity_type, entity_id, total_activities, open_activities, overdue_activities,
                    last_activity_at, next_activity_at, last_inbound_at, last_outbound_at
                )
                SELECT ?, ?, ?, count(*), count(*) FILTER (WHERE a.status = 'planned'),
                    count(*) FILTER (WHERE a.status = 'planned' AND a.due_at < pg_catalog.statement_timestamp()),
                    max(a.completed_at) FILTER (WHERE a.status = 'done'),
                    min(coalesce(a.scheduled_at, a.due_at)) FILTER (WHERE a.status = 'planned'),
                    max(a.completed_at) FILTER (WHERE a.status = 'done' AND a.direction = 'in'),
                    max(a.completed_at) FILTER (WHERE a.status = 'done' AND a.direction = 'out')
                FROM crm.crm_activity_targets t JOIN crm.crm_activities a ON a.company_id = t.company_id AND a.id = t.activity_id
                WHERE t.company_id = ? AND t.entity_type = ? AND t.entity_id = ? AND a.archived_at IS NULL
                ON CONFLICT (company_id, entity_type, entity_id) DO UPDATE SET
                    total_activities = EXCLUDED.total_activities, open_activities = EXCLUDED.open_activities,
                    overdue_activities = EXCLUDED.overdue_activities, last_activity_at = EXCLUDED.last_activity_at,
                    next_activity_at = EXCLUDED.next_activity_at, last_inbound_at = EXCLUDED.last_inbound_at,
                    last_outbound_at = EXCLUDED.last_outbound_at
                SQL, [$company, $target->type, $target->id, $company, $target->type, $target->id]);
        }
    }
}
