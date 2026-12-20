<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Calendar\Domain;

use FlexChassis\Kernel\Problem\DomainProblem;
use FlexCrm\Modules\Calendar\Domain\Problems\CalendarProblems;
use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;
use RRule\RRule;

final readonly class RecurrenceEngine
{
    public function __construct(private RruleFirewall $firewall) {}

    /** @return list<array{local:string, normalized_local:string, utc:DateTimeImmutable, fold:int, dst_adjusted:bool, utc_offset_minutes:int}> */
    public function expand(
        string $local,
        string $timezone,
        ?string $rule,
        DateTimeImmutable $from,
        DateTimeImmutable $until,
        ?int $utcOffsetMinutes = null,
    ): array {
        if ($from >= $until) {
            return [];
        }
        $zone = self::timezone($timezone);
        $start = $this->wallTime($local);
        $first = $this->resolve($start, $zone, true, $utcOffsetMinutes);
        if ($rule === null) {
            return $first['utc'] >= $from && $first['utc'] < $until ? [$first] : [];
        }
        $parts = $this->firewall->parse($rule);
        $count = isset($parts['COUNT']) ? (int) $parts['COUNT'] : PHP_INT_MAX;
        $limit = isset($parts['UNTIL']) ? $this->firewall->until($parts['UNTIL']) : null;
        $localLimit = isset($parts['UNTIL']) && !str_ends_with($parts['UNTIL'], 'Z');
        if ($localLimit && strlen($parts['UNTIL']) === 8) {
            $limit = $limit->setTime(23, 59, 59);
        }
        unset($parts['COUNT'], $parts['UNTIL']);

        $syntheticEnd = $until->setTimezone(new DateTimeZone('UTC'))->modify('+26 hours');
        if ($limit !== null) {
            $syntheticEnd = min($syntheticEnd, $limit->modify('+26 hours'));
        }
        if ($syntheticEnd < $start) {
            return [];
        }
        $this->guardPeriodBudget($parts, $start, $syntheticEnd);
        try {
            $candidates = new RRule($parts + ['DTSTART' => $start, 'UNTIL' => $syntheticEnd]);
            $result = [];
            $accepted = $steps = 0;
            $this->append($first, $start, $from, $until, $limit, $localLimit, $accepted, $result);
            foreach ($candidates as $candidate) {
                if ($accepted >= $count) {
                    break;
                }
                if (++$steps > RruleFirewall::MAX_CANDIDATE_STEPS) {
                    throw RruleFirewall::invalid();
                }
                $candidate = DateTimeImmutable::createFromInterface($candidate);
                if ($candidate <= $start) {
                    continue;
                }
                $resolved = $this->resolve($candidate, $zone, false);
                if ($resolved !== null) {
                    $this->append($resolved, $candidate, $from, $until, $limit, $localLimit, $accepted, $result);
                }
            }

            return $result;
        } catch (InvalidArgumentException) {
            throw RruleFirewall::invalid();
        }
    }

    public function split(string $local, string $timezone, string $rule, DateTimeImmutable $at): array
    {
        $origin = $this->resolve($this->wallTime($local), self::timezone($timezone), true)['utc'];
        $history = $this->expand($local, $timezone, $rule, $origin, $at->modify('+1 second'));
        $current = array_pop($history);
        if ($history === [] || $current === null || $current['utc'] != $at) {
            throw CalendarProblems::invalid('The split must select an occurrence after the first occurrence.');
        }
        $parts = $this->firewall->parse($rule);
        $following = $parts;
        if (isset($following['COUNT'])) {
            $following['COUNT'] = (string) max(1, (int) $following['COUNT'] - count($history));
        }
        unset($parts['COUNT']);
        $parts['UNTIL'] = end($history)['utc']->format('Ymd\THis\Z');

        return ['previous_rule' => $this->serialize($parts), 'following_rule' => $this->serialize($following),
            'following_local' => $current['local']];
    }

    /** @return array{local:string, normalized_local:string, utc:DateTimeImmutable, fold:int, dst_adjusted:bool, utc_offset_minutes:int} */
    public function start(string $local, string $timezone, ?int $utcOffsetMinutes = null): array
    {
        return $this->resolve($this->wallTime($local), self::timezone($timezone), true, $utcOffsetMinutes);
    }

    /**
     * Materialize an all-day interval strictly between local midnights in the event timezone
     * (e.g. 23h on spring-forward day, 25h on fall-back day, never a fixed multiple of 86400s).
     *
     * @return array{local_start:string, start_utc:DateTimeImmutable, end_utc:DateTimeImmutable, duration_seconds:int, dst_adjusted:bool, utc_offset_minutes:int}
     */
    public function allDayRange(string $local, string $timezone, int $allDayDays): array
    {
        if ($allDayDays < 1 || $allDayDays > 366) {
            throw CalendarProblems::invalid('all_day_days must be between 1 and 366.');
        }
        $zone = self::timezone($timezone);
        $wall = $this->wallTime($local);
        $startMidnight = $wall->setTime(0, 0, 0);
        $endMidnight = $startMidnight->modify('+'.$allDayDays.' days');
        $start = $this->resolve($startMidnight, $zone, true);
        $end = $this->resolve($endMidnight, $zone, true);
        $duration = $end['utc']->getTimestamp() - $start['utc']->getTimestamp();
        if ($duration < 1) {
            throw CalendarProblems::invalid('All-day interval produced a non-positive duration.');
        }

        return [
            'local_start' => $start['local'],
            'start_utc' => $start['utc'],
            'end_utc' => $end['utc'],
            'duration_seconds' => $duration,
            'dst_adjusted' => $start['dst_adjusted'] || $end['dst_adjusted'],
            'utc_offset_minutes' => $start['utc_offset_minutes'],
        ];
    }

    public function utcOffsetMinutes(DateTimeImmutable $utc, string $timezone): int
    {
        return intdiv($utc->setTimezone(self::timezone($timezone))->getOffset(), 60);
    }

    public function tzdataVersion(string $timezone): string
    {
        $version = timezone_version_get();
        if ($version !== '0.system') {
            return $version;
        }
        static $systemVersions = [];

        return $systemVersions[$timezone] ??= $version.':'.hash(
            'sha256', serialize(self::timezone($timezone)->getTransitions(-2208988800, 7258118400)),
        );
    }

    private function wallTime(string $local): DateTimeImmutable
    {
        $local = str_replace('T', ' ', $local);
        $date = DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', $local, new DateTimeZone('UTC'));
        if (!$date || $date->format('Y-m-d H:i:s') !== $local) {
            throw CalendarProblems::invalid('Invalid local event start.');
        }

        return $date;
    }

    private static function timezone(string $name): DateTimeZone
    {
        static $zones;
        $zones ??= array_fill_keys(DateTimeZone::listIdentifiers(DateTimeZone::ALL_WITH_BC), true);
        if (!isset($zones[$name])) {
            throw CalendarProblems::invalid('Invalid IANA timezone.');
        }

        return new DateTimeZone($name);
    }

    /** @return array{local:string, normalized_local:string, utc:DateTimeImmutable, fold:int, dst_adjusted:bool, utc_offset_minutes:int}|null */
    private function resolve(DateTimeImmutable $wall, DateTimeZone $zone, bool $explicit, ?int $utcOffsetMinutes = null): ?array
    {
        $timestamp = $wall->getTimestamp();
        $local = $wall->format('Y-m-d H:i:s');
        $candidates = [];
        foreach ($zone->getTransitions($timestamp - 93600, $timestamp + 93600) ?: [] as $transition) {
            $utc = $wall->setTimestamp($timestamp - $transition['offset']);
            if ($utc->setTimezone($zone)->format('Y-m-d H:i:s') === $local) {
                $candidates[$utc->getTimestamp()] = [
                    'utc' => $utc,
                    'utc_offset_minutes' => intdiv((int) $transition['offset'], 60),
                ];
            }
        }
        if ($candidates !== []) {
            ksort($candidates);
            $ordered = array_values($candidates);
            if ($utcOffsetMinutes !== null) {
                foreach ($ordered as $fold => $candidate) {
                    if ($candidate['utc_offset_minutes'] === $utcOffsetMinutes) {
                        return [
                            'local' => $local,
                            'normalized_local' => $local,
                            'utc' => $candidate['utc'],
                            'fold' => $fold,
                            'dst_adjusted' => false,
                            'utc_offset_minutes' => $candidate['utc_offset_minutes'],
                        ];
                    }
                }
                throw CalendarProblems::invalid('utc_offset_minutes does not match the local time in the selected timezone.');
            }

            return [
                'local' => $local,
                'normalized_local' => $local,
                'utc' => $ordered[0]['utc'],
                'fold' => 0,
                'dst_adjusted' => false,
                'utc_offset_minutes' => $ordered[0]['utc_offset_minutes'],
            ];
        }
        if (!$explicit) {
            return null;
        }

        $adjusted = new DateTimeImmutable($local, $zone);
        $adjustedUtc = $adjusted->setTimezone(new DateTimeZone('UTC'));
        $normalizedLocal = $adjustedUtc->setTimezone($zone)->format('Y-m-d H:i:s');

        return [
            'local' => $local,
            'normalized_local' => $normalizedLocal,
            'utc' => $adjustedUtc,
            'fold' => 0,
            'dst_adjusted' => true,
            'utc_offset_minutes' => intdiv($adjusted->getOffset(), 60),
        ];
    }

    private function append(array $entry, DateTimeImmutable $wall, DateTimeImmutable $from, DateTimeImmutable $until,
        ?DateTimeImmutable $limit, bool $localLimit, int &$accepted, array &$result): void
    {
        $utc = $entry['utc'];
        if ($limit !== null && ($localLimit ? $wall : $utc) > $limit) {
            return;
        }
        ++$accepted;
        if ($utc >= $from && $utc < $until) {
            if (count($result) >= RruleFirewall::MAX_INSTANCES) {
                throw RruleFirewall::invalid();
            }
            $result[] = $entry;
        }
    }

    private function guardPeriodBudget(array $parts, DateTimeImmutable $start, DateTimeImmutable $end): void
    {
        $days = $start->diff($end)->days;
        $minimumDays = match ($parts['FREQ']) {
            'WEEKLY' => 7,
            'MONTHLY' => 28,
            'YEARLY' => 365,
            default => 1,
        };
        if (intdiv($days, $minimumDays * (int) ($parts['INTERVAL'] ?? 1)) >= RruleFirewall::MAX_CANDIDATE_STEPS) {
            throw RruleFirewall::invalid();
        }
    }

    private function serialize(array $parts): string
    {
        return implode(';', array_map(static fn (string $key, string $value): string => $key.'='.$value, array_keys($parts), $parts));
    }
}
