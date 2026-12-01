<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Calendar\Infrastructure\Repositories;

use DateTimeImmutable;
use FlexCrm\Modules\Calendar\Contracts\CalendarWakeupStore;
use Illuminate\Database\Connection;

final class PgCalendarWakeupRepository implements CalendarWakeupStore
{
    public function configureReminders(Connection $db, object $event, string $user, array $offsets): void
    {
        $table = $db->table('office_ops.cal_reminders')->useWritePdo();
        $key = ['company_id' => $event->company_id, 'event_id' => $event->id, 'user_id' => $user, 'trigger_kind' => 'before_start'];
        $existing = (clone $table)->where($key);
        $current = $existing->pluck('offset_minutes')->all();
        (clone $existing)->whereNotIn('offset_minutes', $offsets)->delete();
        foreach (array_diff($offsets, $current) as $offset) {
            $table->insert($key + ['offset_minutes' => $offset]);
        }
    }

    public function reminders(Connection $db, object $event): array
    {
        return $db->table('office_ops.cal_reminders')->useWritePdo()
            ->where(['company_id' => $event->company_id, 'event_id' => $event->id, 'trigger_kind' => 'before_start'])
            ->orderBy('id')->lockForUpdate()->get()->all();
    }

    public function setReminderDue(Connection $db, object $reminder, ?DateTimeImmutable $due, ?string $wakeup): void
    {
        $db->table('office_ops.cal_reminders')->where(['company_id' => $reminder->company_id, 'id' => $reminder->id])
            ->update(['next_fire_at' => $due?->format(DATE_ATOM), 'wakeup_id' => $wakeup, 'fired_at' => null]);
    }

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
