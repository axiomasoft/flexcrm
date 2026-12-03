<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Calendar\Infrastructure;

use DateTimeImmutable;
use DateTimeZone;
use FlexCrm\Modules\Calendar\Contracts\CaldavCodec;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexCrm\Modules\Calendar\Domain\Problems\CalendarProblems;
use FlexCrm\Modules\Calendar\Domain\RecurrenceEngine;
use FlexCrm\Modules\Calendar\Domain\RruleFirewall;
use Sabre\VObject\Component;
use Sabre\VObject\Component\VCalendar;
use Sabre\VObject\Property;
use Sabre\VObject\Reader;

final readonly class CaldavEventCodec implements CaldavCodec
{
    public function __construct(private RecurrenceEngine $recurrence, private RruleFirewall $firewall) {}

    public function parse(string $ical): array
    {
        if (strlen($ical) > 262144) {
            throw CalendarProblems::invalid('The calendar object is too large.');
        }
        try {
            $calendar = Reader::read($ical);
            $events = $calendar instanceof VCalendar ? array_values($calendar->select('VEVENT')) : [];
            $masters = array_values(array_filter($events, static fn (Component $event): bool => !isset($event->{'RECURRENCE-ID'})));
            if (count($masters) !== 1 || count($events) > 1001) {
                throw CalendarProblems::invalid('A single master VEVENT is required.');
            }
            $master = $masters[0];
            $fields = $this->fields($master);
            $overrides = [];
            $exceptionSemantics = [];
            $zone = new DateTimeZone($fields['timezone']);
            foreach ($master->select('EXDATE') as $exdate) {
                foreach ($exdate->getDateTimes($zone) as $date) {
                    $overrides[$date->getTimestamp()] = $this->override($date, $zone, ['status' => 'cancelled']);
                }
            }
            foreach ($events as $event) {
                if ($event === $master) {
                    continue;
                }
                $rid = $event->{'RECURRENCE-ID'};
                if (isset($rid['RANGE']) || (string) $event->UID !== $fields['ical_uid'] || isset($event->RRULE)) {
                    throw CalendarProblems::invalid('Invalid recurrence exception.');
                }
                $date = $rid->getDateTime($zone);
                if (isset($exceptionSemantics[$date->getTimestamp()])) {
                    throw CalendarProblems::invalid('Duplicate recurrence exception.');
                }
                $exception = $this->exceptionFields($event);
                $overrides[$date->getTimestamp()] = $this->override($date, $zone, $exception);
                $exceptionSemantics[$date->getTimestamp()] = [$date->getTimestamp(), $exception, $this->signature($event)];
            }
            if ($overrides !== [] && $fields['rrule'] === null) {
                throw CalendarProblems::invalid('Recurrence exceptions require a master rule.');
            }
            ksort($overrides, SORT_NUMERIC);
            ksort($exceptionSemantics, SORT_NUMERIC);
            $semantics = array_diff_key($fields, ['dst_adjusted' => true, 'tzdata_version' => true]);
            $extras = $this->signature($master);
            if ($extras !== []) {
                $semantics['properties'] = $extras;
            }
            $calendarProperties = $this->signature($calendar);
            if ($calendarProperties !== []) {
                $semantics['calendar_properties'] = $calendarProperties;
            }
            if ($exceptionSemantics !== []) {
                $semantics['exceptions'] = array_values($exceptionSemantics);
            }

            return ['fields' => $fields, 'semantics' => $semantics, 'overrides' => array_values($overrides)];
        } catch (\Exception $error) {
            if ($error instanceof DomainProblem) {
                throw $error;
            }

            throw CalendarProblems::invalid('Invalid iCalendar object.');
        }
    }

    public function render(object $record, ?array $overrides = null): string
    {
        $raw = $record->ical_data ?? null;
        $calendar = $raw === null ? new VCalendar() : Reader::read($raw);
        $previousOverrides = [];
        $master = null;
        foreach ($calendar->select('VEVENT') as $component) {
            if (isset($component->{'RECURRENCE-ID'})) {
                $date = $component->{'RECURRENCE-ID'}->getDateTime(new DateTimeZone($record->timezone));
                $previousOverrides[$date->getTimestamp()] = $component;
            } else {
                $master = $component;
            }
        }
        $calendar->remove('VEVENT');
        $master ??= $calendar->createComponent('VEVENT');
        $this->writeFields($master, $record);
        $calendar->add($master);
        if ($record->rrule === null) {
            $master->remove('EXDATE');

            return $calendar->serialize();
        }
        if ($overrides === null) {
            foreach ($previousOverrides as $component) {
                $calendar->add($component);
            }

            return $calendar->serialize();
        }

        $zone = new DateTimeZone($record->timezone);
        $excluded = [];
        foreach ($master->select('EXDATE') as $exdate) {
            foreach ($exdate->getDateTimes($zone) as $date) {
                $excluded[$date->getTimestamp()] = true;
            }
        }
        $keptExclusions = [];
        foreach ($overrides as $override) {
            $recurrence = new DateTimeImmutable($override->recurrence_id_utc);
            $key = $recurrence->getTimestamp();
            $changes = json_decode($override->changes, true, flags: JSON_THROW_ON_ERROR);
            $previous = $previousOverrides[$key] ?? null;
            if ($override->override_kind === 'cancelled' && isset($excluded[$key]) && $previous === null) {
                $keptExclusions[] = $recurrence;
                continue;
            }

            $exception = clone ($previous ?? $calendar->createComponent('VEVENT'));
            $start = isset($changes['dtstart_local'])
                ? $this->recurrence->start($changes['dtstart_local'], $changes['timezone'] ?? $record->timezone)['utc'] : $recurrence;
            $values = (object) ($changes + [
                'dtstart_utc' => $start->format(DATE_ATOM), 'timezone' => $record->timezone,
                'status' => $override->override_kind === 'cancelled' ? 'cancelled' : $record->status,
                'rrule' => null,
            ] + (array) $record);
            $this->writeFields($exception, $values);
            $exception->{'RECURRENCE-ID'} = $recurrence->setTimezone($zone);
            $calendar->add($exception);
        }
        if (count($keptExclusions) !== count($excluded)) {
            $master->remove('EXDATE');
            if ($keptExclusions !== []) {
                $master->add('EXDATE', array_map(static fn (DateTimeImmutable $date) => $date->setTimezone($zone), $keptExclusions));
            }
        }

        return $calendar->serialize();
    }

    private function fields(Component $event): array
    {
        if (!isset($event->UID, $event->DTSTART)) {
            throw CalendarProblems::invalid('UID and DTSTART are required.');
        }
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
            throw CalendarProblems::invalid();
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

        return $fields + ['dst_adjusted' => $resolved['dst_adjusted'], 'tzdata_version' => $this->recurrence->tzdataVersion($timezone)];
    }

    private function exceptionFields(Component $event): array
    {
        if (strtoupper((string) ($event->STATUS ?? '')) === 'CANCELLED' && !isset($event->DTSTART)) {
            return ['status' => 'cancelled'];
        }
        $fields = $this->fields($event);

        return array_intersect_key($fields, array_flip(['title', 'description', 'dtstart_local', 'timezone',
            'duration_seconds', 'status', 'visibility', 'transparency']));
    }

    private function override(DateTimeImmutable $date, DateTimeZone $zone, array $fields): array
    {
        return ['recurrence_id' => $date->format(DATE_ATOM),
            'recurrence_local' => $date->setTimezone($zone)->format('Y-m-d H:i:s'), 'changes' => $fields];
    }

    private function writeFields(Component $event, object $record): void
    {
        $zone = new DateTimeZone($record->timezone);
        $start = (new DateTimeImmutable($record->dtstart_utc))->setTimezone($zone);
        $end = $start->setTimestamp($start->getTimestamp() + (int) $record->duration_seconds);
        foreach (['DTSTART' => $start, 'DTEND' => $end] as $key => $date) {
            if (!isset($event->{$key}) || $event->{$key}->getDateTime($zone) != $date
                || (isset($event->{$key}['TZID']) && (string) $event->{$key}['TZID'] !== $record->timezone)) {
                $event->{$key} = $date;
            }
        }
        foreach ([
            'UID' => $record->ical_uid,
            'DTSTAMP' => (new DateTimeImmutable($record->updated_at))->setTimezone(new DateTimeZone('UTC')),
            'SUMMARY' => $record->title,
            'STATUS' => strtoupper($record->status), 'TRANSP' => strtoupper($record->transparency),
            'CLASS' => $record->visibility === 'default' ? 'PUBLIC' : strtoupper($record->visibility),
        ] as $key => $value) {
            if ($key === 'SUMMARY' && isset($event->SUMMARY)) {
                $event->SUMMARY->setValue($value);
            } else {
                $event->{$key} = $value;
            }
        }
        $event->remove('DURATION');
        foreach (['RRULE' => $record->rrule, 'DESCRIPTION' => $record->description] as $key => $value) {
            if ($value === null) {
                $event->remove($key);
            } elseif (isset($event->{$key})) {
                $event->{$key}->setValue($value);
            } else {
                $event->{$key} = $value;
            }
        }
    }

    private function signature(Component $component): array
    {
        $excluded = match ($component->name) {
            'VCALENDAR' => ['VEVENT', 'VERSION', 'PRODID', 'CALSCALE'],
            'VEVENT' => ['UID', 'DTSTART', 'DTEND', 'DURATION', 'SUMMARY', 'DESCRIPTION', 'RRULE', 'STATUS',
                'TRANSP', 'CLASS', 'DTSTAMP', 'LAST-MODIFIED', 'CREATED', 'RECURRENCE-ID'],
            default => [],
        };
        $signature = [];
        foreach ($component->children() as $child) {
            if (in_array($child->name, $excluded, true)) {
                if ($component->name === 'VEVENT' && in_array($child->name, ['DTSTART', 'DTEND', 'SUMMARY', 'DESCRIPTION'], true)) {
                    $parameters = $this->parameters($child);
                    unset($parameters['TZID']);
                    if ($parameters !== []) {
                        $signature[] = [$child->name, [], $parameters];
                    }
                }
                continue;
            }
            if ($child instanceof Component) {
                $signature[] = [$child->name, $this->signature($child)];
                continue;
            }
            $parts = array_map('strval', $child->getParts());
            if (in_array($child->name, ['EXDATE', 'RDATE', 'CATEGORIES', 'RESOURCES'], true)) {
                foreach ($parts as $part) {
                    $signature[] = [$child->name, [$part], $this->parameters($child)];
                }
            } else {
                $signature[] = [$child->name, $parts, $this->parameters($child)];
            }
        }
        usort($signature, static fn (array $a, array $b): int => strcmp(json_encode($a, JSON_THROW_ON_ERROR), json_encode($b, JSON_THROW_ON_ERROR)));

        return $signature;
    }

    private function parameters(Property $property): array
    {
        $parameters = [];
        foreach ($property->parameters() as $parameter) {
            $values = array_map('strval', $parameter->getParts());
            sort($values, SORT_STRING);
            $parameters[$parameter->name] = $values;
        }
        ksort($parameters, SORT_STRING);

        return $parameters;
    }
}
