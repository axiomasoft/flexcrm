<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Attendance\Infrastructure\Eloquent;

use DateTimeImmutable;
use FlexChassis\Wire\WireError;
use FlexCrm\Modules\Attendance\Domain\T13TimesheetAggregator;
use Illuminate\Database\Connection;
use Illuminate\Database\Query\Builder;

final readonly class TimesheetRepository
{
    public function __construct(private T13TimesheetAggregator $aggregator) {}

    public static function month(string $date): string
    {
        return substr($date, 0, 7).'-01';
    }

    public function fence(Connection $db, string $company, string $month): void
    {
        $this->lock($db, 'att:month:'.$company.':'.$month);
    }

    public function lock(Connection $db, string $key): void
    {
        if ($db->transactionLevel() === 0 || $db->scalar(
            'SELECT pg_catalog.pg_try_advisory_xact_lock(pg_catalog.hashtextextended(?, 920))',
            [$key], false,
        ) !== true) {
            throw new WireError('command_in_progress', 409, 'Retry the attendance operation.', true);
        }
    }

    public function assertOpen(Connection $db, string $company, string $month): void
    {
        $this->fence($db, $company, $month);
        if ($this->latest($db, $company, $month) !== null) {
            throw new WireError('att.timesheet.period_locked', 423, 'The timesheet period is locked.');
        }
    }

    public function latest(Connection $db, string $company, string $month): ?object
    {
        return AttendanceRepository::table($db, 'timesheet_locks', $company)
            ->where('period_start', $month)->orderByDesc('revision_no')->first();
    }

    public function calculate(Connection $db, string $company, string $month, ?string $user = null): array
    {
        $start = new DateTimeImmutable($month);
        $end = $start->modify('+1 month');
        $until = $end->format('Y-m-d');
        $sessions = AttendanceRepository::table($db, 'day_sessions', $company)
            ->whereIn('status', ['confirmed', 'auto_closed'])
            ->where('work_date', '>=', $month)->where('work_date', '<', $until)
            ->when($user !== null, static fn (Builder $q) => $q->where('user_id', $user))->get();
        $pauses = AttendanceRepository::table($db, 'day_pauses', $company)
            ->whereIn('session_id', $sessions->pluck('id'))->where('pause_kind', 'unpaid_meal_108')
            ->get()->groupBy('session_id')->all();
        $holidays = $db->table('office_ops.att_production_calendar_days')->useWritePdo()
            ->where('work_date', '>=', $month)->where('work_date', '<=', $until)
            ->where(static fn (Builder $q) => $q->whereNull('company_id')->orWhere('company_id', $company))
            ->whereIn('day_kind', ['federal_holiday', 'regional_holiday'])->distinct()->pluck('work_date')->all();
        $byDay = [];
        foreach ($sessions as $session) {
            $byDay[$session->user_id][$session->work_date]['sessions'][] = $session;
        }
        $absences = AttendanceRepository::table($db, 'absences', $company)->where('status', 'approved')
            ->whereRaw("period && daterange(?::date, ?::date, '[)')", [$month, $until])
            ->when($user !== null, static fn (Builder $q) => $q->where('user_id', $user))
            ->selectRaw('user_id, kind, lower(period) AS starts_on, upper(period) AS ends_before')->get();
        foreach ($absences as $absence) {
            $last = min($end, new DateTimeImmutable($absence->ends_before));
            for ($day = max($start, new DateTimeImmutable($absence->starts_on)); $day < $last; $day = $day->modify('+1 day')) {
                $date = $day->format('Y-m-d');
                if (in_array($absence->kind, ['vacation', 'additional_vacation'], true) && in_array($date, $holidays, true)) {
                    continue;
                }
                $byDay[$absence->user_id][$date]['absence'] = $absence->kind;
            }
        }
        $rows = [];
        ksort($byDay);
        foreach ($byDay as $employee => $dates) {
            ksort($dates);
            foreach ($dates as $date => $day) {
                $daySessions = $day['sessions'] ?? [];
                $summary = $this->aggregator->aggregate($daySessions, $pauses, $holidays, $day['absence'] ?? null);
                $rows[] = ['user_id' => $employee, 'work_date' => $date] + $summary;
            }
        }

        return $rows;
    }

    public function persistDays(Connection $db, string $company, int $revision, array $rows): void
    {
        foreach ($rows as $row) {
            $codes = $row['codes'];
            unset($row['codes'], $row['unconfirmed_excluded_from_payable_hours']);
            $id = $db->table('office_ops.att_timesheet_daily')->insertGetId(
                ['company_id' => $company, 'revision_no' => $revision] + $row, 'id',
            );
            if ($codes !== []) {
                $db->table('office_ops.att_timesheet_daily_codes')->insert(array_map(
                    static fn (array $code): array => ['company_id' => $company, 'timesheet_daily_id' => $id] + $code,
                    $codes,
                ));
            }
        }
    }
}
