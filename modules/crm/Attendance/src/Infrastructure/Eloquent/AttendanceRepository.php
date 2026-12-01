<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Attendance\Infrastructure\Eloquent;

use FlexChassis\Wire\WireError;
use FlexCrm\Modules\Attendance\Contracts\AttendanceQueryPort;
use FlexCrm\Modules\Attendance\Domain\ScheduleResolver;
use Illuminate\Database\Connection;
use Illuminate\Database\Query\Builder;

final readonly class AttendanceRepository implements AttendanceQueryPort
{
    public function __construct(private ScheduleResolver $resolver, private TimesheetRepository $timesheets) {}

    public static function table(Connection $db, string $table, string $company): Builder
    {
        return $db->table('office_ops.att_'.$table)->useWritePdo()->where('company_id', $company);
    }

    public function schedule(Connection $db, string $company, string $user, string $date): object
    {
        $assignments = $db->select(<<<'SQL'
            SELECT s.*, a.sout_hazard_class
            FROM office_ops.att_schedule_assignments AS a
            JOIN office_ops.att_work_schedules AS s ON (s.company_id, s.id) = (a.company_id, a.schedule_id)
            LEFT JOIN org.org_departments AS d ON d.company_id = a.company_id AND d.id = a.target_id
              AND a.target_kind = 'department' AND d.deleted_at IS NULL
            WHERE a.company_id = ? AND a.effective_period @> ?::date AND NOT s.is_archived
              AND ((a.target_kind = 'user' AND a.target_id = ?)
                OR EXISTS (
                    SELECT 1 FROM org.org_department_members AS m
                    JOIN org.org_departments AS member ON (member.company_id, member.id) = (m.company_id, m.department_id)
                    WHERE m.company_id = a.company_id AND m.user_id = ? AND m.is_primary
                      AND member.deleted_at IS NULL AND d.path OPERATOR(ext.@>) member.path
                ))
            ORDER BY (a.target_kind = 'user') DESC, ext.nlevel(d.path) DESC NULLS LAST, a.id
            LIMIT 1
            SQL, [$company, $date, $user, $user], false);
        $default = self::table($db, 'work_schedules', $company)
            ->where(['is_company_default' => true, 'is_archived' => false])->first();
        $schedule = $this->resolver->resolve($assignments, $default);
        $calendar = $db->table('office_ops.att_production_calendar_days')->useWritePdo()
            ->where(['work_date' => $date, 'workweek_days' => $schedule->workweek_days])
            ->where(static fn (Builder $query) => $query->whereNull('company_id')->orWhere('company_id', $company))
            ->orderByRaw('company_id NULLS LAST')->first()
            ?? throw new WireError('att.schedule.calendar_unavailable', 409, 'The production calendar is unavailable.');
        $schedule->scheduled_minutes = $this->resolver->minutes($schedule, $calendar);

        return $schedule;
    }

    public function holidays(Connection $db, string $company, string $from, string $until): array
    {
        return $db->table('office_ops.att_production_calendar_days')->useWritePdo()
            ->where('work_date', '>=', $from)->where('work_date', '<', $until)
            ->where(static fn (Builder $query) => $query->whereNull('company_id')->orWhere('company_id', $company))
            ->whereIn('day_kind', ['federal_holiday', 'regional_holiday'])->distinct()->pluck('work_date')->all();
    }

    public function timesheet(Connection $db, string $company, string $month, ?string $user = null): array
    {
        $lock = $this->timesheets->latest($db, $company, $month);
        $rows = $lock === null ? $this->timesheets->calculate($db, $company, $month, $user)
            : json_decode($lock->snapshot, true, flags: JSON_THROW_ON_ERROR)['days'];

        return [
            'revision_no' => (int) ($lock->revision_no ?? 1),
            'unconfirmed_excluded_from_payable_hours' => true,
            'days' => $user === null ? $rows : array_values(array_filter($rows, static fn (array $day): bool => $day['user_id'] === $user)),
        ];
    }

    public function session(Connection $db, string $company, string $id): object
    {
        return self::table($db, 'day_sessions', $company)->where('id', $id)->lockForUpdate()->first()
            ?? throw new WireError('att.day.not_found', 404, 'Attendance session was not found.');
    }
}
