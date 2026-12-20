<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Calendar\Application\Services;

use DateTimeImmutable;
use FlexCrm\Modules\Tasks\Contracts\WakeupSchedule;
use FlexCrm\Modules\Tasks\Contracts\WakeupScheduler;
use FlexCrm\Modules\Tasks\Contracts\WakeupTypeRegistry;
use Illuminate\Database\Connection;

final readonly class CalendarWakeupScheduler
{
    public function __construct(
        private WakeupScheduler $wakeup,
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

        return $this->wakeup->schedule($db, $company, $schedule);
    }

    public function cancelPersonalReminder(
        Connection $db,
        string $company,
        string $reminderId,
        int $version,
    ): ?string {
        return $this->wakeup->cancel(
            $db,
            $company,
            WakeupTypeRegistry::CalendarReminder,
            self::personalReminderDedupeKey($reminderId, $version),
        );
    }

    public static function personalReminderDedupeKey(string $reminderId, int $version): string
    {
        return 'personal:'.$reminderId.':v'.$version;
    }

    private function schedule(
        Connection $db,
        string $company,
        string $id,
        DateTimeImmutable $due,
        WakeupTypeRegistry $type,
        string $entity,
    ): string {
        return $this->wakeup->schedule($db, $company, new WakeupSchedule(
            $type,
            $id.':'.$due->getTimestamp(),
            $entity,
            $id,
            $due,
            new \stdClass(),
        ));
    }
}
