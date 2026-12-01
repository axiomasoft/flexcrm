<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Attendance\Infrastructure;

use DateTimeImmutable;
use DateTimeZone;
use Illuminate\Database\Connection;
use InvalidArgumentException;

final class ProductionCalendarSeeder2026_2027
{
    private const HOLIDAYS = ['01-01', '01-02', '01-03', '01-04', '01-05', '01-06', '01-07', '01-08',
        '02-23', '03-08', '05-01', '05-09', '06-12', '11-04'];

    public function seed(Connection $db): void
    {
        foreach ([2026 => '1466', 2027 => '1187'] as $year => $decree) {
            foreach ([5, 6] as $week) {
                $days = $this->days($year, $week);
                foreach (array_chunk($days, 100) as $chunk) {
                    $db->table('office_ops.att_production_calendar_days')->insert($chunk);
                }
                $working = array_filter($days, static fn (array $day): bool => $day['norm_40h_minutes'] > 0);
                $db->table('office_ops.att_production_calendar_years')->insert([
                    'calendar_year' => $year, 'workweek_days' => $week, 'decree_number' => $decree,
                    'workdays' => count($working), 'shortened_days' => count(array_filter(array_column($working, 'pre_holiday'))),
                    'norm_40h_minutes' => array_sum(array_column($working, 'norm_40h_minutes')),
                ]);
            }
        }
    }

    public function days(int $year, int $week): array
    {
        [$off, $on] = match ([$year, $week]) {
            [2026, 5] => [['01-09', '03-09', '05-11', '12-31'], []],
            [2026, 6] => [['03-09', '12-31'], []],
            [2027, 5] => [['02-22', '05-03', '05-10', '06-14', '11-05', '12-31'], ['02-20']],
            [2027, 6] => [['05-10', '12-31'], []],
            default => throw new InvalidArgumentException('No federal calendar for this year and workweek.'),
        };
        $day = new DateTimeImmutable($year.'-01-01', new DateTimeZone('UTC'));
        $rows = [];
        while ((int) $day->format('Y') === $year) {
            $key = $day->format('m-d');
            $weekday = (int) $day->format('N');
            $tomorrow = $day->modify('+1 day');
            $holiday = in_array($key, self::HOLIDAYS, true);
            $transferredOff = in_array($key, $off, true);
            $transferredOn = in_array($key, $on, true);
            $weekend = $weekday > $week && !$transferredOn;
            $preHoliday = !$holiday && !$transferredOff && !$weekend
                && (in_array($tomorrow->format('m-d'), self::HOLIDAYS, true) || $transferredOn);
            $kind = match (true) {
                $holiday => 'federal_holiday',
                $transferredOff => 'transferred_weekend',
                $transferredOn => 'transferred_workday',
                $weekend => 'weekend',
                $preHoliday => 'pre_holiday',
                default => 'workday',
            };
            $base = $week === 5 ? 480 : ($weekday === 6 ? 300 : 420);
            $rows[] = [
                'work_date' => $day->format('Y-m-d'), 'workweek_days' => $week, 'day_kind' => $kind,
                'pre_holiday' => $preHoliday,
                'norm_40h_minutes' => $holiday || $transferredOff || $weekend ? 0 : $base - ($preHoliday ? 60 : 0),
            ];
            $day = $tomorrow;
        }

        return $rows;
    }
}
