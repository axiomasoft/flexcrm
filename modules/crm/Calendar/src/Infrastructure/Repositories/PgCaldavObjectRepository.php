<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Calendar\Infrastructure\Repositories;

use FlexCrm\Modules\Calendar\Contracts\CaldavObjectStore;
use Illuminate\Database\Connection;
use Illuminate\Database\Query\Builder;
use Sabre\DAV\Exception\TooMuchMatches;

final class PgCaldavObjectRepository implements CaldavObjectStore
{
    public function byUri(Connection $db, string $calendar, string $uri): ?object
    {
        return $this->query($db, $calendar)->where('ical_object_uri', $uri)->first();
    }

    public function byUid(Connection $db, string $calendar, string $uid): ?object
    {
        return $db->table('office_ops.cal_events')->useWritePdo()->where(['calendar_id' => $calendar, 'ical_uid' => $uid])->first();
    }

    public function objects(Connection $db, string $calendar): array
    {
        $items = $this->query($db, $calendar)->orderBy('ical_object_uri')->limit(1001)->get();
        if ($items->count() > 1000) {
            throw new TooMuchMatches();
        }

        return $items->all();
    }

    public function changes(Connection $db, object $calendar, ?string $token, ?int $limit): ?array
    {
        $result = ['syncToken' => (string) $calendar->sync_token_seq, 'added' => [], 'modified' => [], 'deleted' => []];
        $max = min($limit ?? 1000, 1000);
        if ($token === null) {
            $result['added'] = array_column($this->objects($db, $calendar->id), 'ical_object_uri');
            if (count($result['added']) > $max) {
                throw new TooMuchMatches();
            }

            return $result;
        }
        if (!ctype_digit($token) || strlen($token) > 18 || (int) $token < 1 || (int) $token > $calendar->sync_token_seq) {
            return null;
        }
        $rows = $db->table('office_ops.cal_calendar_changes')->useWritePdo()->where('calendar_id', $calendar->id)
            ->where('sync_token_seq', '>', $token)->where('sync_token_seq', '<=', $calendar->sync_token_seq)
            ->orderBy('sync_token_seq')->limit(1001)->get();
        if ($rows->count() > 1000) {
            throw new TooMuchMatches();
        }
        $changes = [];
        foreach ($rows as $row) {
            $previous = $changes[$row->object_uri] ?? null;
            $changes[$row->object_uri] = match (true) {
                $previous === 'added' && $row->change_kind === 'deleted' => null,
                $previous === 'added' => 'added',
                $previous === 'deleted' && $row->change_kind === 'added' => 'modified',
                default => $row->change_kind,
            };
        }
        if (count(array_filter($changes)) > $max) {
            throw new TooMuchMatches();
        }
        foreach ($changes as $uri => $kind) {
            if ($kind !== null) {
                $result[$kind][] = $uri;
            }
        }

        return $result;
    }

    public function recordChange(Connection $db, object $event, string $uri, string $kind): void
    {
        $db->statement(<<<'SQL'
            WITH bumped AS (
                UPDATE office_ops.cal_calendars SET sync_token_seq = sync_token_seq + 1, ctag = ctag + 1
                WHERE id = ? AND company_id = ? RETURNING id, company_id, sync_token_seq
            )
            INSERT INTO office_ops.cal_calendar_changes (calendar_id, company_id, sync_token_seq, object_uri, change_kind)
            SELECT id, company_id, sync_token_seq, ?, ? FROM bumped
            SQL, [$event->calendar_id, $event->company_id, $uri, $kind]);
    }

    public function hasActiveResourceBookings(Connection $db, object $event): bool
    {
        return $db->table('office_ops.cal_resource_bookings')->useWritePdo()
            ->where(['company_id' => $event->company_id, 'event_id' => $event->id])
            ->whereIn('status', ['held', 'confirmed'])->exists();
    }

    public function releaseEventBookings(Connection $db, object $event): void
    {
        $db->table('office_ops.cal_resource_bookings')->where(['company_id' => $event->company_id, 'event_id' => $event->id])
            ->whereIn('status', ['held', 'confirmed'])->update(['status' => 'released']);
    }

    private function query(Connection $db, string $calendar): Builder
    {
        return $db->table('office_ops.cal_events')->useWritePdo()->where('calendar_id', $calendar)
            ->whereNotNull('ical_object_uri')->where('status', '<>', 'cancelled');
    }
}
