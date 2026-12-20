<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Calendar\Infrastructure\Repositories;

use DateTimeImmutable;
use DateTimeZone;
use FlexCrm\Modules\Calendar\Domain\CalendarAclResolver;
use FlexCrm\Modules\Calendar\Domain\Problems\CalendarProblems;
use FlexCrm\Modules\Calendar\Domain\RecurrenceEngine;
use Illuminate\Database\ConnectionInterface;

/**
 * Read-only repository for `calendar.workspace.read_window`.
 *
 * Resolves `calendar.*` (v2 canonical) or `office_ops.cal_*` (v1) physical tables on the admitted
 * tenant connection using explicit static SQL queries, applies `CalendarAclResolver` privacy masking,
 * bounds recurrence expansion strictly to `[start, end)`, and never exposes private event titles or
 * details on `view_busy` or `private`/`confidential` events viewed below `EDIT` rank.
 */
final readonly class ReadScheduleWindowRepository
{
    public const int MAX_EXPANDED_OCCURRENCES = 500;
    public const int MAX_DEFERRED_EVENTS = 100;

    public function __construct(
        private CalendarAclResolver $acl,
        private RecurrenceEngine $recurrence,
    ) {}

    /**
     * @param array{start: string, id: string, tieBreaker: string}|null $cursor
     * @return array{
     *     items: list<array<string, mixed>>,
     *     nextCursor: array{start: string, id: string, tieBreaker: string}|null
     * }
     */
    public function readWindow(
        ConnectionInterface $db,
        string $companyId,
        string $actorId,
        DateTimeImmutable $startUtc,
        DateTimeImmutable $endUtc,
        string $tzid,
        bool $busyOnlyCaller,
        int $limit,
        ?array $cursor,
    ): array {
        $isV2 = (bool) $db->scalar("SELECT pg_catalog.to_regclass('calendar.calendars') IS NOT NULL", [], false);
        $rankMap = $this->visibleCalendarRanks($db, $isV2, $companyId, $actorId, CalendarAclResolver::BUSY);

        if ($rankMap === []) {
            return ['items' => [], 'nextCursor' => null];
        }

        $utc = new DateTimeZone('UTC');
        $tz = new DateTimeZone($tzid);
        $startStr = $startUtc->setTimezone($utc)->format(DATE_ATOM);
        $endStr = $endUtc->setTimezone($utc)->format(DATE_ATOM);

        $companyIds = [];
        $calendarIds = [];
        foreach ($rankMap as $calId => $meta) {
            $companyIds[] = $meta['company_id'];
            $calendarIds[] = $calId;
        }
        $companyIdsArr = '{'.implode(',', $companyIds).'}';
        $calendarIdsArr = '{'.implode(',', $calendarIds).'}';

        /** @var array<string, array<string, mixed>> $deduped */
        $deduped = [];

        // 1. Materialized occurrences overlapping half-open [start, end).
        $instRows = $this->fetchMaterializedInstances($db, $isV2, $companyIdsArr, $calendarIdsArr, $endStr, $startStr);
        foreach ($instRows as $row) {
            $item = $this->buildItem(
                row: $row,
                rankMap: $rankMap,
                busyOnlyCaller: $busyOnlyCaller,
                tz: $tz,
                tzid: $tzid,
                utc: $utc,
            );
            if ($item !== null) {
                $deduped[$item['_dedupeKey']] = $item;
            }
        }

        // 2. Direct single-row v2 events (`starts_at_utc`/`ends_at_utc`) without materialized rows.
        if ($isV2) {
            $directRows = $this->fetchDirectV2Events($db, $companyIdsArr, $calendarIdsArr, $endStr, $startStr);
            foreach ($directRows as $row) {
                $item = $this->buildItem(
                    row: $row,
                    rankMap: $rankMap,
                    busyOnlyCaller: $busyOnlyCaller,
                    tz: $tz,
                    tzid: $tzid,
                    utc: $utc,
                );
                if ($item !== null) {
                    $deduped[$item['_dedupeKey']] = $item;
                }
            }
        }

        // 3. Deferred recurrence expansion strictly bounded to [max(start, materialized_until), end).
        $deferredEvents = $this->fetchDeferredEvents($db, $isV2, $companyIdsArr, $calendarIdsArr, $endStr);
        if (count($deferredEvents) > self::MAX_DEFERRED_EVENTS) {
            throw CalendarProblems::invalid('The calendar window requires too many deferred recurrences.');
        }

        $expandedCount = 0;
        foreach ($deferredEvents as $event) {
            $expandFrom = $startUtc;
            if ($event->materialized_until !== null) {
                $horizon = (new DateTimeImmutable((string) $event->materialized_until))->setTimezone($utc);
                if ($horizon > $expandFrom) {
                    $expandFrom = $horizon;
                }
            }
            if ($expandFrom >= $endUtc) {
                continue;
            }

            $overrides = [];
            foreach ($this->fetchOverrides($db, $isV2, (string) $event->company_id, (string) $event->id) as $ov) {
                $overrides[(string) $ov->recurrence_id_local] = $ov;
            }

            $occurrences = $this->recurrence->expand(
                (string) $event->dtstart_local,
                (string) $event->timezone,
                (string) $event->rrule,
                $expandFrom,
                $endUtc,
            );

            foreach ($occurrences as $occ) {
                ++$expandedCount;
                if ($expandedCount > self::MAX_EXPANDED_OCCURRENCES) {
                    throw CalendarProblems::invalid('Too many calendar occurrences in the requested window.');
                }

                $override = $overrides[$occ['local']] ?? null;
                if ($override?->override_kind === 'cancelled') {
                    continue;
                }
                $changes = $override !== null ? json_decode((string) $override->changes, true, 16, JSON_THROW_ON_ERROR) : [];
                $occStart = isset($changes['dtstart_local'])
                    ? $this->recurrence->start((string) $changes['dtstart_local'], (string) ($changes['timezone'] ?? $event->timezone))['utc']
                    : $occ['utc'];
                $duration = (int) ($changes['duration_seconds'] ?? $event->duration_seconds);
                if ($duration < 1 || $duration > 31622400) {
                    continue;
                }
                $occEnd = $occStart->modify('+'.$duration.' seconds');
                if ($occStart >= $endUtc || $occEnd <= $startUtc) {
                    continue;
                }

                $synthetic = (object) [
                    'event_id' => $event->id,
                    'calendar_id' => $event->calendar_id,
                    'recurrence_id_utc' => $occ['utc']->setTimezone($utc)->format(DATE_ATOM),
                    'starts_at' => $occStart->setTimezone($utc)->format(DATE_ATOM),
                    'ends_at' => $occEnd->setTimezone($utc)->format(DATE_ATOM),
                    'status' => $changes['status'] ?? $event->status,
                    'transparency' => $changes['transparency'] ?? $event->transparency,
                    'title' => $changes['title'] ?? $event->title,
                    'visibility' => $changes['visibility'] ?? $event->visibility,
                    'timezone' => $changes['timezone'] ?? $event->timezone,
                    'version' => $event->version,
                    'subject_ref' => $event->subject_ref,
                ];

                $item = $this->buildItem(
                    row: $synthetic,
                    rankMap: $rankMap,
                    busyOnlyCaller: $busyOnlyCaller,
                    tz: $tz,
                    tzid: $tzid,
                    utc: $utc,
                );
                if ($item !== null) {
                    $deduped[$item['_dedupeKey']] = $item;
                }
            }
        }

        $all = array_values($deduped);
        usort($all, static fn (array $a, array $b): int => [
            $a['_sortStart'],
            $a['id'],
            $a['instanceKey'],
        ] <=> [
            $b['_sortStart'],
            $b['id'],
            $b['instanceKey'],
        ]);

        if ($cursor !== null) {
            $cursorStart = (new DateTimeImmutable($cursor['start']))->setTimezone($utc)->format('Y-m-d\TH:i:s.uP');
            $cursorKey = [$cursorStart, $cursor['id'], $cursor['tieBreaker']];
            $all = array_values(array_filter(
                $all,
                static fn (array $item): bool => [$item['_sortStart'], $item['id'], $item['instanceKey']] > $cursorKey,
            ));
        }

        $clampedLimit = max(1, min(200, $limit));
        $hasMore = count($all) > $clampedLimit;
        $page = array_slice($all, 0, $clampedLimit);

        $items = [];
        $nextCursor = null;
        foreach ($page as $entry) {
            $nextCursor = [
                'start' => $entry['_cursorStart'],
                'id' => $entry['id'],
                'tieBreaker' => $entry['instanceKey'],
            ];
            unset($entry['_dedupeKey'], $entry['_sortStart'], $entry['_cursorStart']);
            $items[] = $entry;
        }

        return [
            'items' => $items,
            'nextCursor' => $hasMore ? $nextCursor : null,
        ];
    }

    /** @return list<object> */
    private function fetchMaterializedInstances(
        ConnectionInterface $db,
        bool $isV2,
        string $companyIdsArr,
        string $calendarIdsArr,
        string $endStr,
        string $startStr,
    ): array {
        $bindings = [$companyIdsArr, $calendarIdsArr, $endStr, $startStr, self::MAX_EXPANDED_OCCURRENCES];

        if ($isV2) {
            return $db->select(<<<'SQL'
                SELECT
                    i.event_id,
                    i.calendar_id,
                    i.recurrence_id_utc,
                    i.starts_at,
                    i.ends_at,
                    i.status,
                    i.transparency,
                    COALESCE(o.changes->>'title', e.title) AS title,
                    COALESCE(o.changes->>'visibility', e.visibility) AS visibility,
                    COALESCE(o.changes->>'timezone', e.timezone) AS timezone,
                    COALESCE(e.version, 1)::bigint AS version,
                    e.subject_ref
                FROM calendar.event_instances AS i
                JOIN ROWS FROM (pg_catalog.unnest(?::uuid[]), pg_catalog.unnest(?::uuid[])) AS p(company_id, calendar_id)
                  ON i.company_id = p.company_id AND i.calendar_id = p.calendar_id
                JOIN calendar.events AS e ON e.company_id = i.company_id AND e.id = i.event_id
                LEFT JOIN calendar.event_overrides AS o ON o.company_id = i.company_id AND o.id = i.override_id
                WHERE i.status <> 'cancelled'
                  AND i.starts_at < ?::timestamptz
                  AND i.ends_at > ?::timestamptz
                ORDER BY i.starts_at ASC, i.event_id ASC, i.recurrence_id_utc ASC
                LIMIT ?
                SQL, $bindings, false);
        }

        return $db->select(<<<'SQL'
            SELECT
                i.event_id,
                i.calendar_id,
                i.recurrence_id_utc,
                i.starts_at,
                i.ends_at,
                i.status,
                i.transparency,
                COALESCE(o.changes->>'title', e.title) AS title,
                COALESCE(o.changes->>'visibility', e.visibility) AS visibility,
                COALESCE(o.changes->>'timezone', e.timezone) AS timezone,
                1::bigint AS version,
                NULL::text AS subject_ref
            FROM office_ops.cal_event_instances AS i
            JOIN ROWS FROM (pg_catalog.unnest(?::uuid[]), pg_catalog.unnest(?::uuid[])) AS p(company_id, calendar_id)
              ON i.company_id = p.company_id AND i.calendar_id = p.calendar_id
            JOIN office_ops.cal_events AS e ON e.company_id = i.company_id AND e.id = i.event_id
            LEFT JOIN office_ops.cal_event_overrides AS o ON o.company_id = i.company_id AND o.id = i.override_id
            WHERE i.status <> 'cancelled'
              AND i.starts_at < ?::timestamptz
              AND i.ends_at > ?::timestamptz
            ORDER BY i.starts_at ASC, i.event_id ASC, i.recurrence_id_utc ASC
            LIMIT ?
            SQL, $bindings, false);
    }

    /** @return list<object> */
    private function fetchDirectV2Events(
        ConnectionInterface $db,
        string $companyIdsArr,
        string $calendarIdsArr,
        string $endStr,
        string $startStr,
    ): array {
        return $db->select(<<<'SQL'
            SELECT
                e.id AS event_id,
                e.calendar_id,
                e.starts_at_utc AS recurrence_id_utc,
                e.starts_at_utc AS starts_at,
                e.ends_at_utc AS ends_at,
                e.status,
                e.transparency,
                e.title,
                e.visibility,
                e.timezone,
                COALESCE(e.version, 1)::bigint AS version,
                e.subject_ref
            FROM calendar.events AS e
            JOIN ROWS FROM (pg_catalog.unnest(?::uuid[]), pg_catalog.unnest(?::uuid[])) AS p(company_id, calendar_id)
              ON e.company_id = p.company_id AND e.calendar_id = p.calendar_id
            WHERE e.rrule IS NULL
              AND e.status <> 'cancelled'
              AND e.starts_at_utc IS NOT NULL
              AND e.ends_at_utc IS NOT NULL
              AND e.starts_at_utc < ?::timestamptz
              AND e.ends_at_utc > ?::timestamptz
              AND NOT EXISTS (
                  SELECT 1 FROM calendar.event_instances AS i
                  WHERE i.company_id = e.company_id AND i.event_id = e.id
              )
            ORDER BY e.starts_at_utc ASC, e.id ASC
            LIMIT ?
            SQL, [$companyIdsArr, $calendarIdsArr, $endStr, $startStr, self::MAX_EXPANDED_OCCURRENCES], false);
    }

    /** @return list<object> */
    private function fetchDeferredEvents(
        ConnectionInterface $db,
        bool $isV2,
        string $companyIdsArr,
        string $calendarIdsArr,
        string $endStr,
    ): array {
        $bindings = [$companyIdsArr, $calendarIdsArr, $endStr, $endStr, self::MAX_DEFERRED_EVENTS + 1];

        if ($isV2) {
            return $db->select(<<<'SQL'
                SELECT
                    e.id,
                    e.company_id,
                    e.calendar_id,
                    e.title,
                    e.visibility,
                    e.status,
                    e.transparency,
                    e.timezone,
                    e.dtstart_local,
                    e.dtstart_utc,
                    e.duration_seconds,
                    e.rrule,
                    e.materialized_until,
                    COALESCE(e.version, 1)::bigint AS version,
                    e.subject_ref
                FROM calendar.events AS e
                JOIN ROWS FROM (pg_catalog.unnest(?::uuid[]), pg_catalog.unnest(?::uuid[])) AS p(company_id, calendar_id)
                  ON e.company_id = p.company_id AND e.calendar_id = p.calendar_id
                WHERE e.status <> 'cancelled'
                  AND e.rrule IS NOT NULL
                  AND e.dtstart_local IS NOT NULL
                  AND e.duration_seconds IS NOT NULL
                  AND e.dtstart_utc < ?::timestamptz
                  AND (e.materialized_until IS NULL OR e.materialized_until < ?::timestamptz)
                ORDER BY e.id ASC
                LIMIT ?
                SQL, $bindings, false);
        }

        return $db->select(<<<'SQL'
            SELECT
                e.id,
                e.company_id,
                e.calendar_id,
                e.title,
                e.visibility,
                e.status,
                e.transparency,
                e.timezone,
                e.dtstart_local,
                e.dtstart_utc,
                e.duration_seconds,
                e.rrule,
                e.materialized_until,
                1::bigint AS version,
                NULL::text AS subject_ref
            FROM office_ops.cal_events AS e
            JOIN ROWS FROM (pg_catalog.unnest(?::uuid[]), pg_catalog.unnest(?::uuid[])) AS p(company_id, calendar_id)
              ON e.company_id = p.company_id AND e.calendar_id = p.calendar_id
            WHERE e.status <> 'cancelled'
              AND e.rrule IS NOT NULL
              AND e.dtstart_local IS NOT NULL
              AND e.duration_seconds IS NOT NULL
              AND e.dtstart_utc < ?::timestamptz
              AND (e.materialized_until IS NULL OR e.materialized_until < ?::timestamptz)
            ORDER BY e.id ASC
            LIMIT ?
            SQL, $bindings, false);
    }

    /** @return list<object> */
    private function fetchOverrides(ConnectionInterface $db, bool $isV2, string $companyId, string $eventId): array
    {
        if ($isV2) {
            return $db->select(
                'SELECT recurrence_id_local, override_kind, changes FROM calendar.event_overrides WHERE company_id = ?::uuid AND event_id = ?::uuid',
                [$companyId, $eventId],
                false,
            );
        }

        return $db->select(
            'SELECT recurrence_id_local, override_kind, changes FROM office_ops.cal_event_overrides WHERE company_id = ?::uuid AND event_id = ?::uuid',
            [$companyId, $eventId],
            false,
        );
    }

    /**
     * @param array<string, array{company_id: string, rank: int}> $rankMap
     * @return array<string, mixed>|null
     */
    private function buildItem(
        object $row,
        array $rankMap,
        bool $busyOnlyCaller,
        DateTimeZone $tz,
        string $tzid,
        DateTimeZone $utc,
    ): ?array {
        $calendarId = (string) $row->calendar_id;
        $rank = $rankMap[$calendarId]['rank'] ?? 0;
        if ($rank < CalendarAclResolver::BUSY) {
            return null;
        }

        $status = (string) $row->status;
        $transparency = (string) $row->transparency;
        $visibility = (string) $row->visibility;
        if ($status === 'cancelled') {
            return null;
        }

        $isOpaque = $transparency === 'opaque';
        $isPrivate = in_array($visibility, ['private', 'confidential'], true);
        $masked = $busyOnlyCaller || $rank < CalendarAclResolver::VIEW || ($isPrivate && $rank < CalendarAclResolver::EDIT);

        // When caller only sees busy availability (or a private event below EDIT), never leak transparent events.
        if ($masked && !$isOpaque) {
            return null;
        }

        $startUtc = (new DateTimeImmutable((string) $row->starts_at))->setTimezone($utc);
        $endUtc = (new DateTimeImmutable((string) $row->ends_at))->setTimezone($utc);
        $recurrenceUtc = (new DateTimeImmutable((string) $row->recurrence_id_utc))->setTimezone($utc);
        $eventId = (string) $row->event_id;
        $instanceKey = $eventId.':'.$recurrenceUtc->format(DATE_ATOM);

        $item = [
            'source' => 'calendar',
            'owner' => 'calendar',
            'kind' => $masked ? 'busy_block' : 'event',
            'id' => $eventId,
            'entityId' => $eventId,
            'instanceKey' => $instanceKey,
            'calendarId' => $calendarId,
            'start' => $startUtc->setTimezone($tz)->format(DATE_ATOM),
            'end' => $endUtc->setTimezone($tz)->format(DATE_ATOM),
            'tzid' => $tzid,
            'eventTimezone' => (string) $row->timezone,
            'version' => (int) $row->version,
            'busy' => $isOpaque,
            'busyOnly' => $masked,
            'status' => $masked ? 'confirmed' : $status,
            'allowedActions' => $masked ? [] : ($rank >= CalendarAclResolver::EDIT ? ['open_owner', 'edit'] : ['open_owner']),
            '_dedupeKey' => $instanceKey,
            '_sortStart' => $startUtc->format('Y-m-d\TH:i:s.uP'),
            '_cursorStart' => $startUtc->format('Y-m-d\TH:i:s.uP'),
        ];

        if (!$masked) {
            $item['title'] = (string) $row->title;
            $item['visibility'] = $visibility;
            $item['transparency'] = $transparency;
            if ($row->subject_ref !== null && $row->subject_ref !== '') {
                $item['subjectRef'] = (string) $row->subject_ref;
            }
        }

        return $item;
    }

    /**
     * @return array<string, array{company_id: string, rank: int}>
     */
    private function visibleCalendarRanks(
        ConnectionInterface $db,
        bool $isV2,
        string $companyId,
        string $actorId,
        int $minRank,
    ): array {
        $rows = $isV2
            ? $db->select(<<<'SQL'
                SELECT
                    c.id,
                    c.company_id,
                    c.kind,
                    c.owner_user_id,
                    c.company_default_acl,
                    COALESCE((
                        SELECT MAX(s.access_rank)
                        FROM calendar.calendar_shares AS s
                        WHERE s.company_id = c.company_id
                          AND s.calendar_id = c.id
                          AND s.grantee_type = 'user'
                          AND s.grantee_id = ?::uuid
                    ), 0)::integer AS share_rank
                FROM calendar.calendars AS c
                ORDER BY c.id ASC
                LIMIT 200
                SQL, [$actorId], false)
            : $db->select(<<<'SQL'
                SELECT
                    c.id,
                    c.company_id,
                    c.kind,
                    c.owner_user_id,
                    c.company_default_acl,
                    COALESCE((
                        SELECT MAX(s.access_rank)
                        FROM office_ops.cal_calendar_shares AS s
                        WHERE s.company_id = c.company_id
                          AND s.calendar_id = c.id
                          AND s.grantee_type = 'user'
                          AND s.grantee_id = ?::uuid
                    ), 0)::integer AS share_rank
                FROM office_ops.cal_calendars AS c
                ORDER BY c.id ASC
                LIMIT 200
                SQL, [$actorId], false);

        $map = [];
        foreach ($rows as $row) {
            $rank = $this->acl->rank($row, $actorId, $companyId, (int) $row->share_rank);
            if ($rank >= $minRank) {
                $map[(string) $row->id] = [
                    'company_id' => (string) $row->company_id,
                    'rank' => $rank,
                ];
            }
        }

        return $map;
    }
}
