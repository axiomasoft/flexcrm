<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Calendar\Domain;

use FlexChassis\Kernel\Problem\DomainProblem;
use FlexCrm\Modules\Calendar\Domain\Problems\CalendarProblems;
final class FreeBusySweepLine
{
    /** Each offered slot has a host that is available for its full duration. */
    public function slots(array $segments, int $duration): array
    {
        $continuous = [];
        $nextEnd = [];
        for ($i = count($segments) - 1; $i >= 0; --$i) {
            $segment = $segments[$i];
            $previous = $segments[$i + 1] ?? null;
            $ends = [];
            foreach ($segment['hosts'] ?: [''] as $host) {
                $ends[$host] = $previous !== null && $segment['end'] === $previous['start']
                    ? ($nextEnd[$host] ?? $segment['end']) : $segment['end'];
            }
            $continuous[$i] = $nextEnd = $ends;
        }

        $result = [];
        $cursor = PHP_INT_MIN;
        foreach ($segments as $key => $segment) {
            $end = max($continuous[$key]);
            $start = max($cursor, $segment['start']);
            while ($start < $segment['end'] && $start + $duration <= $end) {
                $cursor = $start + $duration;
                $hosts = array_keys(array_filter($continuous[$key], static fn (int $until): bool => $until >= $cursor));
                $result[] = ['start' => $start, 'end' => $cursor, 'hosts' => $hosts === [''] ? [] : $hosts];
                if (count($result) === 1000) {
                    return $result;
                }
                $start = $cursor;
            }
        }

        return $result;
    }

    /** @param array<string,list<array{start:int,end:int,transparency:string,status:string}>> $busy */
    public function available(int $from, int $until, array $busy, array $fixed, array $roundRobin = []): array
    {
        $fixed = array_values(array_unique($fixed));
        $roundRobin = array_values(array_unique($roundRobin));
        $users = array_values(array_unique([...$fixed, ...$roundRobin]));
        if ($from >= $until || $until - $from > 62 * 86400 || count($users) > 20 || $users === []) {
            throw CalendarProblems::invalid('The free/busy window must cover at most 62 days and 20 users.');
        }
        if (array_diff($users, array_keys($busy)) !== []) {
            throw CalendarProblems::denied();
        }
        $points = [$from => [], $until => []];
        foreach ($users as $user) {
            foreach ($busy[$user] as $entry) {
                $start = max($from, $entry['start']);
                $end = min($until, $entry['end']);
                if ($start >= $end || $entry['status'] === 'cancelled' || $entry['transparency'] !== 'opaque') {
                    continue;
                }
                $points[$start][$user] = ($points[$start][$user] ?? 0) + 1;
                $points[$end][$user] = ($points[$end][$user] ?? 0) - 1;
            }
        }
        ksort($points, SORT_NUMERIC);
        $result = $active = [];
        $previous = $from;
        foreach ($points as $time => $deltas) {
            $available = static fn (string $user): bool => ($active[$user] ?? 0) === 0;
            $hosts = array_values(array_filter($roundRobin, $available));
            if ($time > $previous && count(array_filter($fixed, $available)) === count($fixed)
                && ($roundRobin === [] || $hosts !== [])) {
                $last = array_key_last($result);
                if ($last !== null && $result[$last]['end'] === $previous && $result[$last]['hosts'] === $hosts) {
                    $result[$last]['end'] = $time;
                } else {
                    $result[] = ['start' => $previous, 'end' => $time, 'hosts' => $hosts];
                }
            }
            foreach ($deltas as $user => $delta) {
                $active[$user] = ($active[$user] ?? 0) + $delta;
            }
            $previous = $time;
        }

        return $result;
    }
}
