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
 * tenant connection, applies `CalendarAclResolver` privacy masking, bounds recurrence expansion
 * strictly to `[start, end)`, and never exposes private event titles or details on `view_busy`
 * or `private`/`confidential` events viewed below `EDIT` rank.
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
        $tables = $this->resolveTables($db);
        $minRank = $busyOnlyCaller ? CalendarAclResolver::BUSY : CalendarAclResolver::BUSY;
        $rankMap = $this->visibleCalendarRanks($db, $tables, $companyId, $actorId, $minRank);

        if ($rankMap === []) {
            return ['items' => [], 'nextCursor' => null];
        }

        $utc = new DateTimeZone('UTC');
        $tz = new DateTimeZone($tzid);
        $startStr = $startUtc->setTimezone($utc)->format(DATE_ATOM);
        $endStr = $endUtc->setTimezone($utc)->format(DATE_ATOM);

        $pairPlaceholders = implode(', ', array_fill(0, count($rankMap), '(?::uuid, ?::uuid)'));
        $pairBindings = [];
        foreach ($rankMap as $calId => $meta) {
            $pairBindings[] = $meta['company_id'];
            $pairBindings[] = $calId;
        }

        $hasVersionCol = $this->hasColumn($db, $tables['events'], 'version');
        $hasSubjectRefCol = $this->hasColumn($db, $tables['events'], 'subject_ref');
        $hasDirectRangeCols = $this->hasColumn($db, $tables['events'], 'starts_at_utc')
            && $this->hasColumn($db, $tables['events'], 'ends_at_utc');

        $versionSelect = $hasVersionCol ? 'COALESCE(e.version, 1)::bigint AS version' : '1::bigint AS version';
        $subjectSelect = $hasSubjectRefCol ? 'e.subject_ref' : 'NULL::text AS subject_ref';

        /** @var array<string, array<string, mixed>> $deduped */
        $deduped = [];

        // 1. Materialized occurrences overlapping half-open [start, end).
        $instRows = $db->select(<<<SQL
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
                {$versionSelect},
                {$subjectSelect}
            FROM {$tables['instances']} AS i
            JOIN {$tables['events']} AS e ON e.company_id = i.company_id AND e.id = i.event_id
            LEFT JOIN {$tables['overrides']} AS o ON o.company_id = i.company_id AND o.id = i.override_id
            WHERE (i.company_id, i.calendar_id) IN ({$pairPlaceholders})
              AND i.status <> 'cancelled'
              AND i.starts_at < ?::timestamptz
              AND i.ends_at > ?::timestamptz
            ORDER BY i.starts_at ASC, i.event_id ASC, i.recurrence_id_utc ASC
            LIMIT ?
            SQL, [...$pairBindings, $endStr, $startStr, self::MAX_EXPANDED_OCCURRENCES], false);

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
        if ($hasDirectRangeCols) {
            $directRows = $db->select(<<<SQL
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
                    {$versionSelect},
                    {$subjectSelect}
                FROM {$tables['events']} AS e
                WHERE (e.company_id, e.calendar_id) IN ({$pairPlaceholders})
                  AND e.rrule IS NULL
                  AND e.status <> 'cancelled'
                  AND e.starts_at_utc IS NOT NULL
                  AND e.ends_at_utc IS NOT NULL
                  AND e.starts_at_utc < ?::timestamptz
                  AND e.ends_at_utc > ?::timestamptz
                  AND NOT EXISTS (
                      SELECT 1 FROM {$tables['instances']} AS i
                      WHERE i.company_id = e.company_id AND i.event_id = e.id
                  )
                ORDER BY e.starts_at_utc ASC, e.id ASC
                LIMIT ?
                SQL, [...$pairBindings, $endStr, $startStr, self::MAX_EXPANDED_OCCURRENCES], false);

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
        $deferredEvents = $db->select(<<<SQL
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
                {$versionSelect},
                {$subjectSelect}
            FROM {$tables['events']} AS e
            WHERE (e.company_id, e.calendar_id) IN ({$pairPlaceholders})
              AND e.status <> 'cancelled'
              AND e.rrule IS NOT NULL
              AND e.dtstart_local IS NOT NULL
              AND e.duration_seconds IS NOT NULL
              AND e.dtstart_utc < ?::timestamptz
              AND (e.materialized_until IS NULL OR e.materialized_until < ?::timestamptz)
            ORDER BY e.id ASC
            LIMIT ?
            SQL, [...$pairBindings, $endStr, $endStr, self::MAX_DEFERRED_EVENTS + 1], false);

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
            $overrideRows = $db->select(
                "SELECT recurrence_id_local, override_kind, changes FROM {$tables['overrides']} WHERE company_id = ?::uuid AND event_id = ?::uuid",
                [$event->company_id, $event->id],
                false,
            );
            foreach ($overrideRows as $ov) {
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
     * @param array{calendars: string, shares: string, events: string, instances: string, overrides: string} $tables
     * @return array<string, array{company_id: string, rank: int}>
     */
    private function visibleCalendarRanks(
        ConnectionInterface $db,
        array $tables,
        string $companyId,
        string $actorId,
        int $minRank,
    ): array {
        $rows = $db->select(<<<SQL
            SELECT
                c.id,
                c.company_id,
                c.kind,
                c.owner_user_id,
                c.company_default_acl,
                COALESCE((
                    SELECT MAX(s.access_rank)
                    FROM {$tables['shares']} AS s
                    WHERE s.company_id = c.company_id
                      AND s.calendar_id = c.id
                      AND (
                          (s.grantee_type = 'user' AND s.grantee_id = ?::uuid)
                          OR (s.grantee_type = 'department' AND EXISTS (
                              SELECT 1
                              FROM org.org_department_members AS m
                              JOIN org.org_departments AS d
                                ON d.company_id = m.company_id AND d.id = m.department_id
                              WHERE m.company_id = s.company_id
                                AND m.department_id = s.grantee_id
                                AND m.user_id = ?::uuid
                                AND d.deleted_at IS NULL
                          ))
                          OR (s.grantee_type = 'group' AND EXISTS (
                              SELECT 1
                              FROM access.acc_node_ancestors AS g
                              WHERE g.company_id = s.company_id
                                AND g.ancestor_id = s.grantee_id
                                AND g.resource_type = 'group_membership'
                                AND g.descendant_id = ?::uuid
                                AND g.depth = 1
                          ))
                      )
                ), 0)::integer AS share_rank
            FROM {$tables['calendars']} AS c
            ORDER BY c.id ASC
            LIMIT 200
            SQL, [$actorId, $actorId, $actorId], false);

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

    /**
     * @return array{calendars: string, shares: string, events: string, instances: string, overrides: string}
     */
    private function resolveTables(ConnectionInterface $db): array
    {
        $hasV2 = (bool) $db->scalar("SELECT pg_catalog.to_regclass('calendar.calendars') IS NOT NULL", [], false);
        if ($hasV2) {
            return [
                'calendars' => 'calendar.calendars',
                'shares' => 'calendar.calendar_shares',
                'events' => 'calendar.events',
                'instances' => 'calendar.event_instances',
                'overrides' => 'calendar.event_overrides',
            ];
        }

        return [
            'calendars' => 'office_ops.cal_calendars',
            'shares' => 'office_ops.cal_calendar_shares',
            'events' => 'office_ops.cal_events',
            'instances' => 'office_ops.cal_event_instances',
            'overrides' => 'office_ops.cal_event_overrides',
        ];
    }

    private function hasColumn(ConnectionInterface $db, string $qualifiedTable, string $column): bool
    {
        [$schema, $table] = explode('.', $qualifiedTable, 2);

        return (bool) $db->scalar(
            'SELECT 1 FROM pg_catalog.pg_attribute a
             JOIN pg_catalog.pg_class c ON c.oid = a.attrelid
             JOIN pg_catalog.pg_namespace n ON n.oid = c.relnamespace
             WHERE n.nspname = ? AND c.relname = ? AND a.attname = ? AND NOT a.attisdropped AND a.attnum > 0
             LIMIT 1',
            [$schema, $table, $column],
            false,
        );
    }
}
