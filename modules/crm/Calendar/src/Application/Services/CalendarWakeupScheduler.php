<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Calendar\Application\Services;

use DateTimeImmutable;
use FlexChassis\Kernel\Database\StateMachineSqlGuard;
use FlexCrm\Modules\Tasks\Contracts\WakeupScheduler;
use FlexCrm\Modules\Tasks\Contracts\WakeupSchedule;
use FlexCrm\Modules\Tasks\Contracts\WakeupTypeRegistry;
use Illuminate\Database\Connection;

final readonly class CalendarWakeupScheduler
{
    public function __construct(
        private WakeupScheduler $wakeup,
        private ?StateMachineSqlGuard $stateGuard = null,
    ) {}

    public function horizon(Connection $db, string $company, string $id, DateTimeImmutable $due): void
    {
        $monthStart = $due->setTimezone(new \DateTimeZone('UTC'))->modify('first day of next month midnight');
        $this->schedule($db, $company, $id, $monthStart, WakeupTypeRegistry::CalendarHorizon, 'cal.event');
    }

    public function resourceHold(Connection $db, string $company, string $id, DateTimeImmutable $due): void
    {
        $this->schedule($db, $company, $id, $due, WakeupTypeRegistry::CalendarResourceHold, 'cal.resource_booking');
    }

    public function publicHold(Connection $db, string $company, string $id, DateTimeImmutable $due): void
    {
        $this->schedule($db, $company, $id, $due, WakeupTypeRegistry::CalendarBookingHold, 'cal.booking_hold');
    }

    public function rotation(Connection $db, string $company, string $id, DateTimeImmutable $due): void
    {
        $this->schedule($db, $company, $id, $due->modify('+180 days'), WakeupTypeRegistry::CalendarSecretRotationAudit, 'cal.sync_connection');
        $this->schedule($db, $company, $id, $due->modify('+365 days +1 second'), WakeupTypeRegistry::CalendarSecretRotationAudit, 'cal.sync_connection');
    }

    public function reminder(Connection $db, string $company, string $id, DateTimeImmutable $due): string
    {
        return $this->schedule($db, $company, $id, $due, WakeupTypeRegistry::CalendarReminder, 'cal.reminder');
    }

    public function personalReminder(
        Connection $db,
        string $company,
        string $reminderId,
        string $ownerId,
        int $version,
        DateTimeImmutable $due,
    ): string {
        $schedule = new WakeupSchedule(
            WakeupTypeRegistry::CalendarReminder,
            self::personalReminderDedupeKey($reminderId, $version),
            'cal.personal_reminder',
            $reminderId,
            $due,
            (object) ['owner_id' => $ownerId, 'version' => $version],
        );

        return $this->scheduleWakeup($db, $company, $schedule);
    }

    public function cancelPersonalReminder(
        Connection $db,
        string $company,
        string $reminderId,
        int $version,
    ): ?string {
        $dedupeKey = self::personalReminderDedupeKey($reminderId, $version);
        if (!$this->usesV2Wakeups($db)) {
            return $this->wakeup->cancel($db, $company, WakeupTypeRegistry::CalendarReminder, $dedupeKey);
        }

        if ($db->transactionLevel() < 1) {
            throw new \LogicException('Wakeup cancellation requires a tenant transaction.');
        }
        WakeupSchedule::assertKey($dedupeKey);
        $cancelSql = static fn (): ?object => $db->selectOne(<<<'SQL'
            UPDATE tasks.wakeups
               SET status = 'cancelled',
                   completed_at = pg_catalog.clock_timestamp(),
                   lease_owner = NULL,
                   lease_token = NULL,
                   lease_expires_at = NULL
             WHERE company_id = ?
               AND wakeup_type = ?
               AND dedupe_key = ?
               AND status IN ('pending', 'leased')
            RETURNING id
            SQL, [$company, WakeupTypeRegistry::CalendarReminder->value, $dedupeKey], false);
        $row = $this->stateGuard !== null
            ? $this->stateGuard->runGuarded('tasks.wakeup', ['tasks.wakeups'], $cancelSql, $db)
            : $cancelSql();

        return is_object($row) && isset($row->id) ? (string) $row->id : null;
    }

    public static function personalReminderDedupeKey(string $reminderId, int $version): string
    {
        return 'personal:'.$reminderId.':v'.$version;
    }

    private function schedule(Connection $db, string $company, string $id, DateTimeImmutable $due, WakeupTypeRegistry $type,
        string $entity): string
    {
        return $this->scheduleWakeup($db, $company, new WakeupSchedule(
            $type, $id.':'.$due->getTimestamp(), $entity, $id, $due, new \stdClass(),
        ));
    }

    private function scheduleWakeup(Connection $db, string $company, WakeupSchedule $wakeup): string
    {
        if (!$this->usesV2Wakeups($db)) {
            return $this->wakeup->schedule($db, $company, $wakeup);
        }

        if ($db->transactionLevel() < 1) {
            throw new \LogicException('Wakeup scheduling requires a tenant transaction.');
        }
        $dueAt = $wakeup->dueAt->format('Y-m-d\TH:i:s.uP');
        $row = $db->selectOne(<<<'SQL'
            INSERT INTO tasks.wakeups (company_id, wakeup_type, dedupe_key, entity_type, entity_id, due_at, available_at, payload_json)
            VALUES (?, ?, ?, ?, ?, ?, ?, CAST(? AS jsonb))
            ON CONFLICT (company_id, wakeup_type, dedupe_key) WHERE status IN ('pending', 'leased')
            DO SELECT FOR NO KEY UPDATE
            RETURNING id
            SQL, [
                $company, $wakeup->type->value, $wakeup->dedupeKey, $wakeup->entityType, $wakeup->entityId,
                $dueAt, $dueAt, json_encode($wakeup->payload, JSON_THROW_ON_ERROR),
            ], false);

        return is_object($row) && isset($row->id)
            ? (string) $row->id
            : throw new \LogicException('Wakeup schedule did not return an ID.');
    }

    private function usesV2Wakeups(Connection $db): bool
    {
        return (bool) $db->scalar("SELECT pg_catalog.to_regclass('tasks.wakeups') IS NOT NULL", [], false);
    }
}
