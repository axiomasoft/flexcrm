<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Calendar\Application\Actions;

use FlexCrm\Modules\Calendar\Contracts\CalendarEventStore;
use FlexCrm\Modules\Calendar\Contracts\CalendarSyncStore;
use FlexCrm\Modules\Calendar\Contracts\CaldavObjectStore;
use FlexCrm\Modules\Calendar\Contracts\CaldavCodec;
use Illuminate\Database\Connection;

final readonly class RecordCalendarChangeAction
{
    public function __construct(private CalendarEventStore $events, private CaldavObjectStore $dav,
        private CalendarSyncStore $sync, private CaldavCodec $codec) {}

    public function execute(Connection $db, object $event, string $kind, ?string $raw = null, bool $stage = true): string
    {
        $uri = $event->ical_object_uri ?? $event->id.'.ics';
        $ical = $raw ?? $this->codec->render($event);
        $this->events->save($db, $event->company_id, $event->id, ['ical_object_uri' => $uri, 'ical_data' => $ical]);
        $this->dav->recordChange($db, $event, $uri, $kind);
        if ($event->status === 'cancelled') {
            $this->dav->releaseEventBookings($db, $event);
        }
        if ($stage) {
            $this->sync->stage($db, $event, $ical);
        }

        return '"'.hash('sha256', $ical).'"';
    }
}
