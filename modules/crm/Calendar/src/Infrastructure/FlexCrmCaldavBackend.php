<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Calendar\Infrastructure;

use DateTimeImmutable;
use FlexChassis\Kernel\Database\ScopedDatabasePort;
use FlexCrm\Modules\Calendar\Application\Actions\MaterializeOccurrencesAction;
use FlexCrm\Modules\Calendar\Application\Actions\RecordCalendarChangeAction;
use FlexCrm\Modules\Calendar\Application\Services\CalendarWakeupScheduler;
use FlexCrm\Modules\Calendar\Contracts\CalendarEventStore;
use FlexCrm\Modules\Calendar\Contracts\CalendarQueryPort;
use FlexCrm\Modules\Calendar\Contracts\CaldavObjectStore;
use FlexCrm\Modules\Calendar\Domain\CalendarAclResolver as Acl;
use FlexCrm\Modules\Calendar\Domain\CalendarProblem;
use Illuminate\Database\Connection;
use Illuminate\Support\Str;
use Sabre\CalDAV\Backend\AbstractBackend;
use Sabre\CalDAV\Backend\SyncSupport;
use Sabre\CalDAV\Property\SupportedCalendarComponentSet;
use Sabre\DAV\Exception\BadRequest;
use Sabre\DAV\Exception\Conflict;
use Sabre\DAV\Exception\Forbidden;
use Sabre\DAV\Exception\NotFound;

final class FlexCrmCaldavBackend extends AbstractBackend implements SyncSupport
{
    public function __construct(private readonly ScopedDatabasePort $database, private readonly CalendarQueryPort $calendars,
        private readonly CalendarEventStore $events, private readonly CaldavObjectStore $objects, private readonly CaldavEventCodec $codec,
        private readonly MaterializeOccurrencesAction $materialize, private readonly RecordCalendarChangeAction $changes,
        private readonly CalendarWakeupScheduler $wakeups) {}

    public function getCalendarsForUser($principalUri): array
    {
        return $this->database->run(function () use ($principalUri): array {
            $scope = $this->database->scope();
            if ($scope->actorId === null || $principalUri !== 'principals/'.$scope->actorId) {
                return [];
            }
            $rows = $this->calendars->calendars($this->database->connection(), $scope, Acl::EDIT);

            return array_values(array_map(static fn (object $row): array => [
                'id' => $row->id, 'uri' => $row->caldav_uri, 'principaluri' => $principalUri,
                '{DAV:}displayname' => $row->name,
                '{http://sabredav.org/ns}sync-token' => (string) $row->sync_token_seq,
                '{http://calendarserver.org/ns/}getctag' => (string) $row->ctag,
                '{urn:ietf:params:xml:ns:caldav}supported-calendar-component-set' => new SupportedCalendarComponentSet(['VEVENT']),
            ], array_filter($rows, static fn (object $row): bool => $row->owner_user_id === $scope->actorId)));
        });
    }

    public function createCalendar($principalUri, $calendarUri, array $properties): never
    {
        throw new Forbidden();
    }

    public function deleteCalendar($calendarId): never
    {
        throw new Forbidden();
    }

    public function getCalendarObjects($calendarId): array
    {
        return $this->within($calendarId, fn (Connection $db): array =>
            array_map($this->project(...), $this->objects->objects($db, $calendarId)));
    }

    public function getCalendarObject($calendarId, $objectUri): ?array
    {
        return $this->within($calendarId, function (Connection $db) use ($calendarId, $objectUri): ?array {
            $row = $this->objects->byUri($db, $calendarId, $objectUri);

            return $row === null ? null : $this->project($row);
        });
    }

    public function createCalendarObject($calendarId, $objectUri, $calendarData): string
    {
        return $this->save($calendarId, $objectUri, $calendarData, true);
    }

    public function updateCalendarObject($calendarId, $objectUri, $calendarData): string
    {
        return $this->save($calendarId, $objectUri, $calendarData, false);
    }

    public function deleteCalendarObject($calendarId, $objectUri): void
    {
        $this->within($calendarId, function (Connection $db) use ($calendarId, $objectUri): void {
            $row = $this->objects->byUri($db, $calendarId, $objectUri) ?? throw new NotFound();
            $row = $this->events->event($db, $row->id, true);
            if ($row->paired_crm_activity_id !== null) {
                throw new Forbidden();
            }
            $event = $this->events->save($db, $row->company_id, $row->id, ['status' => 'cancelled']);
            $this->materialize->execute($db, $event, new DateTimeImmutable(), false);
            $this->changes->execute($db, $event, 'deleted');
        }, true);
    }

    public function getChangesForCalendar($calendarId, $syncToken, $syncLevel, $limit = null): ?array
    {
        return $this->within($calendarId, fn (Connection $db, object $calendar): ?array =>
            $this->objects->changes($db, $calendar, $syncToken === null ? null : (string) $syncToken, $limit === null ? null : (int) $limit));
    }

    private function save(string $calendarId, string $uri, string $ical, bool $create): string
    {
        if (!preg_match('/\A[A-Za-z0-9._~-]{1,250}\.ics\z/', $uri)) {
            throw new BadRequest('Invalid calendar object name.');
        }
        try {
            $parsed = $this->codec->parse($ical);
        } catch (CalendarProblem) {
            throw new BadRequest('Invalid iCalendar object.');
        }

        return $this->within($calendarId, function (Connection $db, object $calendar) use ($uri, $ical, $parsed, $create): string {
            $fields = $parsed['fields'];
            $current = $this->objects->byUri($db, $calendar->id, $uri);
            if ($create) {
                if ($current !== null || $this->objects->byUid($db, $calendar->id, $fields['ical_uid']) !== null) {
                    throw new Conflict();
                }
            } elseif ($current === null) {
                throw new NotFound();
            } else {
                $current = $this->events->event($db, $current->id, true);
                if ($current->paired_crm_activity_id !== null || $fields['ical_uid'] !== $current->ical_uid
                    || ($fields['rrule'] !== null && $this->objects->hasActiveResourceBookings($db, $current))) {
                    throw new Forbidden();
                }
            }
            $event = $this->events->save($db, $calendar->company_id, $current->id ?? (string) Str::uuid7(),
                $fields + ['calendar_id' => $calendar->id, 'ical_object_uri' => $uri]);
            $this->events->replaceOverrides($db, $event, $parsed['overrides']);
            $this->materialize->execute($db, $event, new DateTimeImmutable(), false);
            if ($event->rrule !== null && $event->status !== 'cancelled') {
                $this->wakeups->horizon($db, $event->company_id, $event->id, new DateTimeImmutable());
            }

            return $this->changes->execute($db, $event, $event->status === 'cancelled' ? 'deleted' : ($create ? 'added' : 'modified'), $ical);
        }, true);
    }

    private function within(string $calendarId, callable $work, bool $lock = false): mixed
    {
        try {
            return $this->database->run(function () use ($calendarId, $work, $lock): mixed {
                $db = $this->database->connection();
                $scope = $this->database->scope();
                $calendar = $this->calendars->calendar($db, $scope, $calendarId, Acl::EDIT, $lock);
                if ($scope->actorId === null || $calendar->owner_user_id !== $scope->actorId) {
                    throw new NotFound();
                }

                return $work($db, $calendar);
            });
        } catch (CalendarProblem $error) {
            throw match ($error->status) {
                404 => new NotFound(),
                409 => new Conflict(),
                422 => new BadRequest('Invalid iCalendar object.'),
                default => new Forbidden(),
            };
        }
    }

    private function project(object $row): array
    {
        return ['id' => $row->id, 'uri' => $row->ical_object_uri, 'calendardata' => $row->ical_data, 'component' => 'vevent',
            'etag' => '"'.hash('sha256', $row->ical_data).'"', 'size' => strlen($row->ical_data),
            'lastmodified' => (new DateTimeImmutable($row->updated_at))->getTimestamp()];
    }
}
