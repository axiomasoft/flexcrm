<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Calendar\Domain;

final class FreeBusySweepLine
{
    /** @param array<string,list<array{start:int,end:int,transparency:string,status:string}>> $busy */
    public function available(int $from, int $until, array $busy, array $fixed, array $roundRobin = []): array
    {
        $fixed = array_values(array_unique($fixed));
        $roundRobin = array_values(array_unique($roundRobin));
        $users = array_values(array_unique([...$fixed, ...$roundRobin]));
        if ($from >= $until || $until - $from > 62 * 86400 || count($users) > 20 || $users === []) {
            throw CalendarProblem::invalid('The free/busy window must cover at most 62 days and 20 users.');
        }
        if (array_diff($users, array_keys($busy)) !== []) {
            throw CalendarProblem::denied();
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
