<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Calendar\Infrastructure;

use FlexCrm\Modules\Calendar\Contracts\CaldavCodec;
use DateTimeImmutable;
use DateTimeZone;
use FlexCrm\Modules\Calendar\Domain\CalendarProblem;
use FlexCrm\Modules\Calendar\Domain\RecurrenceEngine;
use FlexCrm\Modules\Calendar\Domain\RruleFirewall;
use Sabre\VObject\Component\VCalendar;
use Sabre\VObject\Reader;

final readonly class CaldavEventCodec implements CaldavCodec
{
    public function __construct(private RecurrenceEngine $recurrence, private RruleFirewall $firewall) {}

    public function parse(string $ical): array
    {
        if (strlen($ical) > 262144) {
            throw CalendarProblem::invalid('The calendar object is too large.');
        }
        try {
            $calendar = Reader::read($ical);
            $events = $calendar instanceof VCalendar ? $calendar->select('VEVENT') : [];
            if (count($events) !== 1 || isset($events[0]->{'RECURRENCE-ID'}) || !isset($events[0]->UID, $events[0]->DTSTART)) {
                throw CalendarProblem::invalid('A single master VEVENT is required.');
            }
            $event = $events[0];
            $uid = (string) $event->UID;
            $begin = $event->DTSTART->getDateTime(new DateTimeZone('UTC'));
            $end = $event->DTEND?->getDateTime(new DateTimeZone('UTC'))
                ?? (isset($event->DURATION) ? $begin->add($event->DURATION->getDateInterval())
                    : $begin->modify($event->DTSTART->hasTime() ? '+1 second' : '+1 day'));
            $timezone = isset($event->DTSTART['TZID']) ? (string) $event->DTSTART['TZID'] : 'UTC';
            $encodedStart = (string) $event->DTSTART;
            $local = $begin->setTimezone(new DateTimeZone($timezone))->format('Y-m-d H:i:s');
            if (preg_match('/\A(\d{4})(\d{2})(\d{2})T(\d{2})(\d{2})(\d{2})(?:Z)?\z/', $encodedStart, $match)) {
                $local = sprintf('%s-%s-%s %s:%s:%s', ...array_slice($match, 1));
            }
            $resolved = $this->recurrence->start($local, $timezone);
            $duration = $end->getTimestamp() - $begin->getTimestamp();
            if ($uid === '' || strlen($uid) > 1024 || $duration < 1 || $duration > 31622400) {
                throw CalendarProblem::invalid();
            }
            $parts = isset($event->RRULE) ? $this->firewall->parse((string) $event->RRULE) : [];
            ksort($parts);
            foreach ($parts as $key => $value) {
                if (str_starts_with($key, 'BY')) {
                    $values = explode(',', $value);
                    sort($values, SORT_STRING);
                    $parts[$key] = implode(',', array_unique($values));
                }
            }
            $rule = $parts === [] ? null : implode(';', array_map(
                static fn (string $key, string $value): string => $key.'='.$value, array_keys($parts), $parts,
            ));
            $fields = [
                'ical_uid' => $uid, 'title' => (string) ($event->SUMMARY ?? ''), 'description' => isset($event->DESCRIPTION) ? (string) $event->DESCRIPTION : null,
                'dtstart_local' => $resolved['local'], 'timezone' => $timezone, 'dtstart_utc' => $resolved['utc']->format(DATE_ATOM),
                'duration_seconds' => $duration, 'rrule' => $rule,
                'status' => match (strtoupper((string) ($event->STATUS ?? ''))) {
                    'CANCELLED' => 'cancelled', 'TENTATIVE' => 'tentative', default => 'confirmed',
                },
                'transparency' => strcasecmp((string) ($event->TRANSP ?? ''), 'TRANSPARENT') === 0 ? 'transparent' : 'opaque',
                'visibility' => match (strtoupper((string) ($event->CLASS ?? ''))) {
                    'PRIVATE' => 'private', 'CONFIDENTIAL' => 'confidential', default => 'public',
                },
            ];

            return ['fields' => $fields + ['dst_adjusted' => $resolved['dst_adjusted'], 'tzdata_version' => $this->recurrence->tzdataVersion($timezone)],
                'semantics' => $fields];
        } catch (\Exception $error) {
            if ($error instanceof CalendarProblem) {
                throw $error;
            }

            throw CalendarProblem::invalid('Invalid iCalendar object.');
        }
    }

    public function render(object $record): string
    {
        $calendar = new VCalendar();
        $start = (new DateTimeImmutable($record->dtstart_utc))->setTimezone(new DateTimeZone($record->timezone));
        $end = $start->setTimestamp($start->getTimestamp() + (int) $record->duration_seconds);
        $event = $calendar->add('VEVENT', [
            'UID' => $record->ical_uid,
            'DTSTAMP' => (new DateTimeImmutable($record->updated_at))->setTimezone(new DateTimeZone('UTC')),
            'DTSTART' => $start,
            'DTEND' => $end,
            'SUMMARY' => $record->title,
            'STATUS' => strtoupper($record->status),
            'TRANSP' => strtoupper($record->transparency),
            'CLASS' => $record->visibility === 'default' ? 'PUBLIC' : strtoupper($record->visibility),
        ]);
        if ($record->rrule !== null) {
            $event->add('RRULE', $record->rrule);
        }
        if ($record->description !== null) {
            $event->add('DESCRIPTION', $record->description);
        }

        return $calendar->serialize();
    }
}
