<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Attendance\Domain;

use DateTimeImmutable;
use DateTimeZone;

final class T13TimesheetAggregator
{
    public const TIMEZONE = 'Europe/Moscow';

    private const BUCKETS = [
        'day_minutes' => 0,
        'night_minutes' => 0,
        'holiday_day_minutes' => 0,
        'holiday_night_minutes' => 0,
    ];

    public function aggregate(array $sessions, array $pausesBySession, array $holidays, ?string $absenceKind = null): array
    {
        $seconds = self::BUCKETS;
        $confirmed = false;
        $unconfirmed = false;
        foreach ($sessions as $session) {
            if ($session->status !== 'confirmed') {
                $unconfirmed = $unconfirmed || $session->status === 'auto_closed';
                continue;
            }
            $confirmed = true;
            $start = new DateTimeImmutable($session->started_at);
            $stop = new DateTimeImmutable($session->stopped_at);
            $intervals = [[$start, $stop]];
            foreach ($pausesBySession[$session->id] ?? [] as $pause) {
                if ($pause->pause_kind === 'unpaid_meal_108' && $pause->ended_at !== null) {
                    $intervals = $this->subtract($intervals, new DateTimeImmutable($pause->started_at), new DateTimeImmutable($pause->ended_at));
                }
            }
            foreach ($intervals as [$from, $until]) {
                $this->allocate($seconds, $from, $until, $holidays);
            }
        }

        $minutes = [];
        $remainder = 0;
        foreach ($seconds as $bucket => $duration) {
            $minutes[$bucket] = intdiv($duration + $remainder, 60);
            $remainder = ($duration + $remainder) % 60;
        }
        $codes = $confirmed ? $this->workedCodes($minutes) : [];
        if ($unconfirmed) {
            $codes[] = ['letter_code' => 'НН', 'numeric_code' => 30, 'payable_minutes' => 0];
        } elseif (!$confirmed && $absenceKind !== null) {
            [$letter, $code] = match ($absenceKind) {
                'vacation' => ['ОТ', 9],
                'additional_vacation' => ['ОД', 10],
                'sick_leave' => ['Б', 19],
                'day_off' => ['В', 26],
                'unpaid_leave' => ['ДО', 16],
                'business_trip' => ['К', 6],
                'truancy' => ['ПР', 24],
            };
            $codes[] = ['letter_code' => $letter, 'numeric_code' => $code, 'payable_minutes' => 0];
        }

        return $minutes + [
            'worked_minutes' => array_sum($minutes),
            'codes' => $codes,
            'unconfirmed_excluded_from_payable_hours' => true,
        ];
    }

    private function subtract(array $intervals, DateTimeImmutable $from, DateTimeImmutable $until): array
    {
        $remaining = [];
        foreach ($intervals as [$start, $end]) {
            if ($from >= $end || $until <= $start) {
                $remaining[] = [$start, $end];
                continue;
            }
            if ($start < $from) {
                $remaining[] = [$start, $from];
            }
            if ($until < $end) {
                $remaining[] = [$until, $end];
            }
        }

        return $remaining;
    }

    private function allocate(array &$seconds, DateTimeImmutable $from, DateTimeImmutable $until, array $holidays): void
    {
        $cursor = $from->setTimezone(new DateTimeZone(self::TIMEZONE));
        while ($cursor < $until) {
            $hour = (int) $cursor->format('G');
            $night = $hour < 6 || $hour >= 22;
            $holiday = in_array($cursor->format('Y-m-d'), $holidays, true);
            $boundary = match (true) {
                $hour < 6 => $cursor->setTime(6, 0),
                $hour < 22 => $cursor->setTime(22, 0),
                default => $cursor->modify('tomorrow'),
            };
            $end = min($until, $boundary);
            $bucket = ($holiday ? 'holiday_' : '').($night ? 'night_minutes' : 'day_minutes');
            $seconds[$bucket] += $end->getTimestamp() - $cursor->getTimestamp();
            $cursor = $end;
        }
    }

    private function workedCodes(array $minutes): array
    {
        $codes = [];
        foreach ([
            ['Я', 1, $minutes['day_minutes']],
            ['Н', 2, $minutes['night_minutes'] + $minutes['holiday_night_minutes']],
            ['РВ', 3, $minutes['holiday_day_minutes']],
        ] as [$letter, $code, $payable]) {
            if ($payable > 0) {
                $codes[] = ['letter_code' => $letter, 'numeric_code' => $code, 'payable_minutes' => $payable];
            }
        }

        return $codes;
    }
}
