<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Calendar\Application\Services;

use DateTimeImmutable;
use FlexCrm\Modules\Tasks\Contracts\WakeupPort;
use FlexCrm\Modules\Tasks\Domain\Wakeup\WakeupSchedule;
use FlexCrm\Modules\Tasks\Domain\Wakeup\WakeupTypeRegistry;
use Illuminate\Database\Connection;

final readonly class CalendarWakeupScheduler
{
    public function __construct(private WakeupPort $wakeup) {}

    public function horizon(Connection $db, string $company, string $id, DateTimeImmutable $due): void
    {
        $monthStart = $due->modify('first day of next month midnight');
        for ($month = 0; $month < 13; ++$month) {
            $this->schedule($db, $company, $id, $monthStart->modify('+'.$month.' months'), WakeupTypeRegistry::CalendarHorizon, 'cal.event');
        }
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

    private function schedule(Connection $db, string $company, string $id, DateTimeImmutable $due, WakeupTypeRegistry $type,
        string $entity): string
    {
        return $this->wakeup->schedule($db, $company, new WakeupSchedule(
            $type, $id.':'.$due->getTimestamp(), $entity, $id, $due, new \stdClass(),
        ));
    }
}
