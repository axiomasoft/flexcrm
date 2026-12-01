<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Calendar\Infrastructure\Repositories;

use DateTimeImmutable;
use FlexCrm\Modules\Calendar\Contracts\CalendarWakeupStore;
use Illuminate\Database\Connection;

final class PgCalendarWakeupRepository implements CalendarWakeupStore
{
    public function reminder(Connection $db, string $company, string $id, DateTimeImmutable $due): ?object
    {
        return $db->selectOne(<<<'SQL'
            UPDATE office_ops.cal_reminders AS r SET fired_at = pg_catalog.clock_timestamp()
            FROM office_ops.cal_events AS e
            WHERE r.company_id = ? AND r.id = ? AND e.company_id = r.company_id AND e.id = r.event_id
              AND e.status <> 'cancelled' AND r.fired_at IS NULL AND r.next_fire_at = ?
              AND r.next_fire_at <= pg_catalog.clock_timestamp()
            RETURNING r.event_id, r.user_id
            SQL, [$company, $id, $due->format(DATE_ATOM)], false);
    }
}
