<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Calendar\Application\Actions;

use DateTimeImmutable;
use FlexCrm\Modules\Calendar\Application\Services\CalendarWakeupScheduler;
use FlexCrm\Modules\Calendar\Contracts\CalendarWakeupStore;

use FlexCrm\Modules\Calendar\Contracts\CalendarEventStore;
use FlexCrm\Modules\Calendar\Contracts\CalendarSyncStore;
use FlexCrm\Modules\Calendar\Contracts\CaldavObjectStore;
use FlexCrm\Modules\Calendar\Contracts\CaldavCodec;
use Illuminate\Database\Connection;

final readonly class RecordCalendarChangeAction
{
    public function __construct(private CalendarEventStore $events, private CaldavObjectStore $dav,
        private CalendarSyncStore $sync, private CaldavCodec $codec,
        private CalendarWakeupStore $reminders, private CalendarWakeupScheduler $wakeups) {}

    public function execute(Connection $db, object $event, string $kind, ?string $raw = null, bool $stage = true,
        ?string $reminderUser = null, ?array $reminderOffsets = null): string
    {
        $uri = $event->ical_object_uri ?? $event->id.'.ics';
        $ical = $raw ?? $this->codec->render($event, $this->events->overrides($db, $event->id));
        $this->events->save($db, $event->company_id, $event->id, ['ical_object_uri' => $uri, 'ical_data' => $ical]);
        $this->dav->recordChange($db, $event, $uri, $kind);
        if ($event->status === 'cancelled') {
            $this->dav->releaseEventBookings($db, $event);
        }
        if ($reminderUser !== null && $reminderOffsets !== null) {
            $this->reminders->configureReminders($db, $event, $reminderUser, $reminderOffsets);
        }
        $this->scheduleReminders($db, $event);
        if ($stage) {
            $this->sync->stage($db, $event, $ical);
        }

        return '"'.hash('sha256', $ical).'"';
    }

    private function scheduleReminders(Connection $db, object $event): void
    {
        $start = new DateTimeImmutable($event->dtstart_utc);
        $now = new DateTimeImmutable();
        foreach ($this->reminders->reminders($db, $event) as $reminder) {
            $due = $start->setTimestamp($start->getTimestamp() - $reminder->offset_minutes * 60);
            $previous = $reminder->next_fire_at === null ? null : new DateTimeImmutable($reminder->next_fire_at);
            if ($event->status !== 'cancelled' && $due == $previous) {
                continue;
            }
            if ($event->status === 'cancelled' || $due <= $now) {
                if ($previous !== null) {
                    $this->reminders->setReminderDue($db, $reminder, null, null);
                }
                continue;
            }
            $wakeup = $this->wakeups->reminder($db, $event->company_id, $reminder->id, $due);
            $this->reminders->setReminderDue($db, $reminder, $due, $wakeup);
        }
    }
}
