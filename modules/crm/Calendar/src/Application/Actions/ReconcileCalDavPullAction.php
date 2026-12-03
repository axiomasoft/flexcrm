<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Calendar\Application\Actions;

use DateTimeImmutable;
use FlexCrm\Modules\Calendar\Application\Services\CalendarWakeupScheduler;
use FlexCrm\Modules\Calendar\Contracts\CalendarEventStore;
use FlexCrm\Modules\Calendar\Contracts\CalendarSyncStore;
use FlexCrm\Modules\Calendar\Contracts\CaldavObjectStore;
use FlexCrm\Modules\Calendar\Domain\CalSyncJcsHasher;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexCrm\Modules\Calendar\Domain\Problems\CalendarProblems;
use FlexCrm\Modules\Calendar\Contracts\CaldavCodec;
use Illuminate\Database\Connection;
use Illuminate\Support\Str;

final readonly class ReconcileCalDavPullAction
{
    public function __construct(private CalendarSyncStore $sync, private CalendarEventStore $events, private CaldavObjectStore $objects,
        private CalSyncJcsHasher $hashes, private CaldavCodec $codec, private MaterializeOccurrencesAction $materialize,
        private RecordCalendarChangeAction $changes, private CalendarWakeupScheduler $wakeups) {}

    public function execute(Connection $db, object $connection, array $pull, array $decoded): void
    {
        $old = $this->sync->mapsByHref($db, $connection->id);
        $seen = [];
        foreach ($pull['items'] as $index => $item) {
            $href = $item['href'];
            $seen[$href] = true;
            if ($item['ical'] === null) {
                $this->cancel($db, $old[$href] ?? null);
                continue;
            }
            $data = $decoded[$index];
            $remote = $data['fields'];
            $map = $this->sync->map($db, $connection, $remote['ical_uid']);
            $hash = $this->hashes->hash($data['semantics']);
            $fields = ['external_href' => $href, 'external_etag' => $item['etag'], 'last_synced_hash' => $hash, 'raw_ical' => $item['ical']];
            $intent = $this->sync->uncertain($db, $map);
            $matched = $intent !== null && $intent->sent_ical !== null
                && hash_equals($hash, $this->hashIcal($intent->sent_ical));
            if ($this->hashes->isEcho($hash, $item['etag'], $map->last_synced_hash, $map->last_pushed_etag)) {
                $this->sync->updateMap($db, $map->id, $fields);
                if ($intent !== null) {
                    $this->sync->recover($db, $intent, $matched, !hash_equals($hash, $this->hashIcal($intent->ical_data)));
                }
                continue;
            }

            $local = $map->cal_event_id === null ? $this->objects->byUid($db, $connection->calendar_id, $remote['ical_uid'])
                : $this->events->event($db, $map->cal_event_id);
            if ($local !== null) {
                $local = $this->events->event($db, $local->id, true);
            }
            if ($local?->paired_crm_activity_id !== null
                || ($local !== null && $remote['rrule'] !== null && $this->objects->hasActiveResourceBookings($db, $local))) {
                throw CalendarProblems::fromCode('cal.sync.paired_meeting_conflict', 409, 'A linked meeting requires a CRM update.');
            }
            $baseIcal = $matched ? $intent->sent_ical : $map->raw_ical;
            $base = $baseIcal === null ? null : $this->codec->parse($baseIcal);
            $ours = $local === null ? null : $this->codec->parse($local->ical_data ?? $this->codec->render($local));
            [$merged, $conflicts] = $this->merge($ours['fields'] ?? null, $base['fields'] ?? null, $remote);
            $keepLocalOverrides = $ours !== null && $base !== null
                && $base['overrides'] === $data['overrides'] && $base['overrides'] !== $ours['overrides'] && $merged['rrule'] !== null;
            $event = $this->events->save($db, $connection->company_id, $local->id ?? (string) Str::uuid7(),
                $merged + ['calendar_id' => $connection->calendar_id, 'ical_data' => $item['ical']]);
            if (!$keepLocalOverrides || $event->rrule === null) {
                $this->events->replaceOverrides($db, $event, $event->rrule === null ? [] : $data['overrides']);
            }
            $this->materialize->execute($db, $event, new DateTimeImmutable(), false);
            $push = $merged !== $remote || $keepLocalOverrides;
            $ical = $push ? $this->codec->render($event, $this->events->overrides($db, $event->id)) : $item['ical'];
            $this->changes->execute($db, $event, $event->status === 'cancelled' ? 'deleted' : ($local === null ? 'added' : 'modified'),
                $ical, false);
            $this->sync->updateMap($db, $map->id, $fields + ['cal_event_id' => $event->id, 'last_pushed_etag' => null,
                'last_conflict_fields' => json_encode($conflicts, JSON_THROW_ON_ERROR)]);
            $this->sync->acceptRemote($db, $connection->id, $event->id);
            if ($push) {
                $this->sync->stage($db, $event, $ical, $connection->id);
            }
            if ($event->rrule !== null && $event->status !== 'cancelled') {
                $this->wakeups->horizon($db, $event->company_id, $event->id, new DateTimeImmutable());
            }
        }

        if ($pull['complete']) {
            foreach (array_diff_key($old, $seen) as $map) {
                $this->cancel($db, $map);
            }
        }
        $this->sync->checkpoint($db, $connection->id, $pull['cursor']);
    }

    private function cancel(Connection $db, ?object $map): void
    {
        if ($map?->cal_event_id === null) {
            return;
        }
        if ($map->external_etag === null) {
            $this->sync->retryAbsentCreate($db, $map);

            return;
        }
        $event = $this->events->event($db, $map->cal_event_id, true);
        if ($event->paired_crm_activity_id !== null) {
            throw CalendarProblems::fromCode('cal.sync.paired_meeting_conflict', 409, 'A linked meeting requires a CRM update.');
        }
        if ($event->status !== 'cancelled') {
            $event = $this->events->save($db, $event->company_id, $event->id, ['status' => 'cancelled']);
            $this->materialize->execute($db, $event, new DateTimeImmutable(), false);
            $this->changes->execute($db, $event, 'deleted', stage: false);
        }
        $this->sync->acceptRemote($db, $map->connection_id, $event->id);
        $this->sync->updateMap($db, $map->id, ['external_etag' => null, 'last_pushed_etag' => null, 'last_synced_hash' => null]);
    }

    private function hashIcal(string $ical): string
    {
        return $this->hashes->hash($this->codec->parse($ical)['semantics']);
    }

    private function merge(?array $local, ?array $base, array $remote): array
    {
        if ($local === null || $base === null) {
            return [$remote, []];
        }
        $result = $remote;
        $conflicts = [];
        $groups = [['dtstart_local', 'timezone', 'dtstart_utc', 'dst_adjusted', 'duration_seconds', 'rrule'], ['title'],
            ['description'], ['status'], ['transparency'], ['visibility']];
        foreach ($groups as $keys) {
            $keys = array_flip($keys);
            $before = array_intersect_key($base, $keys);
            $ours = array_intersect_key($local, $keys);
            $theirs = array_intersect_key($remote, $keys);
            if ($before === $theirs) {
                $result = array_replace($result, $ours);
            } elseif ($before !== $ours && $ours !== $theirs) {
                $conflicts = [...$conflicts, ...array_keys($keys)];
            }
        }

        return [$result, $conflicts];
    }
}
