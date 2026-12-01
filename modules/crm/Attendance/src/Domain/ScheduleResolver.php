<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Attendance\Domain;

use FlexChassis\Wire\WireError;

final readonly class ScheduleResolver
{
    public function __construct(private TkRfNormCalculator $norm) {}

    public function resolve(array $rankedAssignments, ?object $default): object
    {
        return ($rankedAssignments[0] ?? $default)
            ?? throw new WireError('att.schedule.not_configured', 409, 'No active work schedule applies.');
    }

    public function minutes(object $schedule, object $calendarDay): int
    {
        if ((int) $calendarDay->norm_40h_minutes === 0) {
            return 0;
        }
        $base40h = (int) $calendarDay->norm_40h_minutes + ($calendarDay->pre_holiday ? 60 : 0);
        $base = intdiv($base40h * (int) $schedule->weekly_norm_minutes, 2400);

        return $this->norm->scheduledDay(
            $base, $schedule->schedule_type === 'part_time' ? (int) $schedule->fte_bps : 10000,
            (bool) $calendarDay->pre_holiday,
        );
    }
}
