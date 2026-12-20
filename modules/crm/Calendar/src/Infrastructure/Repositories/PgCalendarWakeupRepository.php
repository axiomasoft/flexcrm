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
        $table = $db->table($this->remindersTable($db))->useWritePdo();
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
        return $db->table($this->remindersTable($db))->useWritePdo()
            ->where(['company_id' => $event->company_id, 'event_id' => $event->id, 'trigger_kind' => 'before_start'])
            ->orderBy('id')->lockForUpdate()->get()->all();
    }

    public function setReminderDue(Connection $db, object $reminder, ?DateTimeImmutable $due, ?string $wakeup): void
    {
        $db->table($this->remindersTable($db))->where(['company_id' => $reminder->company_id, 'id' => $reminder->id])
            ->update(['next_fire_at' => $due?->format(DATE_ATOM), 'wakeup_id' => $wakeup, 'fired_at' => null]);
    }

    public function reminder(Connection $db, string $company, string $id, DateTimeImmutable $due): ?object
    {
        $remindersTable = $this->remindersTable($db);
        $eventsTable = $this->eventsTable($db);

        return $db->selectOne(<<<SQL
            UPDATE {$remindersTable} AS r SET fired_at = pg_catalog.clock_timestamp()
            FROM {$eventsTable} AS e
            WHERE r.company_id = ? AND r.id = ? AND e.company_id = r.company_id AND e.id = r.event_id
              AND e.status <> 'cancelled' AND r.fired_at IS NULL AND r.next_fire_at = ?
              AND r.next_fire_at <= pg_catalog.clock_timestamp()
            RETURNING r.event_id, r.user_id
            SQL, [$company, $id, $due->format(DATE_ATOM)], false);
    }

    private function remindersTable(Connection $db): string
    {
        return (bool) $db->scalar("SELECT pg_catalog.to_regclass('calendar.reminders') IS NOT NULL", [], false)
            ? 'calendar.reminders'
            : 'office_ops.cal_reminders';
    }

    private function eventsTable(Connection $db): string
    {
        return (bool) $db->scalar("SELECT pg_catalog.to_regclass('calendar.events') IS NOT NULL", [], false)
            ? 'calendar.events'
            : 'office_ops.cal_events';
    }

    public function isPersonalReminderRecipientEligible(
        Connection $db,
        string $companyId,
        string $ownerId,
    ): bool {
        $eligible = $db->scalar(
            'SELECT calendar.personal_reminder_recipient_eligible_v1(?::uuid, ?::uuid)',
            [$companyId, $ownerId],
            false,
        );

        return $eligible === true || $eligible === 1 || $eligible === 't' || $eligible === '1';
    }

    public function firePersonalReminder(
        Connection $db,
        string $companyId,
        string $reminderId,
        string $ownerId,
        int $version,
        string $wakeupId,
        string $leaseOwner,
        int $leaseToken,
    ): bool {
        $fired = $db->scalar(
            'SELECT calendar.fire_personal_reminder_v1(?::uuid, ?::uuid, ?::uuid, ?::bigint, ?::uuid, ?, ?::bigint)',
            [$companyId, $reminderId, $ownerId, $version, $wakeupId, $leaseOwner, $leaseToken],
            false,
        );

        return $fired === true || $fired === 1 || $fired === 't' || $fired === '1';
    }
}
