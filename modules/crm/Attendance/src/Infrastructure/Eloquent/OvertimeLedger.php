<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Attendance\Infrastructure\Eloquent;

use FlexCrm\Modules\Attendance\Domain\Overtime144FzCalculator;
use Illuminate\Database\Connection;

final readonly class OvertimeLedger
{
    public function __construct(private Overtime144FzCalculator $calculator, private TimesheetRepository $timesheets) {}

    public function allocate(Connection $db, string $company, string $month, array $rows, ?object $prior): array
    {
        $year = (int) substr($month, 0, 4);
        $this->timesheets->lock($db, 'att:overtime:'.$company.':'.$year);
        $settings = AttendanceRepository::table($db, 'tenant_compliance_settings', $company)->first();
        $sessions = AttendanceRepository::table($db, 'day_sessions', $company)->where('status', 'confirmed')
            ->where('work_date', '>=', $month)->where('work_date', '<', (new \DateTimeImmutable($month))->modify('+1 month')->format('Y-m-d'))
            ->get(['user_id', 'work_date', 'scheduled_minutes', 'sout_hazard_class'])->groupBy(['user_id', 'work_date']);
        $previous = [];
        foreach ($prior === null ? [] : json_decode($prior->snapshot, true, flags: JSON_THROW_ON_ERROR)['days'] as $day) {
            $employee = $day['user_id'];
            foreach (['overtime_150_minutes', 'overtime_200_minutes'] as $key) {
                $previous[$employee][$key] = ($previous[$employee][$key] ?? 0) + ($day[$key] ?? 0);
            }
        }
        $ledgers = [];
        foreach ($rows as &$row) {
            $employee = $row['user_id'];
            $current = $sessions->get($employee)?->get($row['work_date']);
            $row['overtime_150_minutes'] = $row['overtime_200_minutes'] = 0;
            if ($current === null) {
                continue;
            }
            $ledger = &$ledgers[$employee];
            if ($ledger === null) {
                $stored = $this->record($db, $company, $employee, $year);
                $ledger = [
                    'overtime_150_minutes' => (int) ($stored?->overtime_150_minutes ?? 0) - ($previous[$employee]['overtime_150_minutes'] ?? 0),
                    'overtime_200_minutes' => (int) ($stored?->overtime_200_minutes ?? 0) - ($previous[$employee]['overtime_200_minutes'] ?? 0),
                ];
            }
            $hazard = $current->every(static fn (object $session): bool => in_array($session->sout_hazard_class, ['1', '2', '3.1', '3.2'], true))
                ? '3.2' : null;
            $requested = max(0, $row['day_minutes'] + $row['night_minutes'] - (int) $current->max('scheduled_minutes'));
            $split = $this->calculator->calculate(
                $requested, array_sum($ledger), (bool) ($settings?->collective_agreement_240h_enabled ?? false), $hazard,
            );
            foreach (['overtime_150_minutes', 'overtime_200_minutes'] as $key) {
                $row[$key] = $split[$key];
                $ledger[$key] += $split[$key];
            }
            unset($ledger);
        }
        unset($row);

        foreach ($ledgers + $previous as $employee => $amounts) {
            if (!isset($ledgers[$employee])) {
                $stored = $this->record($db, $company, $employee, $year);
                foreach ($amounts as $key => $minutes) {
                    $amounts[$key] = (int) ($stored?->{$key} ?? 0) - $minutes;
                }
            }
            $db->table('office_ops.att_overtime_ytd_ledger')->upsert([[
                'company_id' => $company, 'user_id' => $employee, 'calendar_year' => $year,
                'annual_cap_minutes' => array_sum($amounts) > 7200 || (($settings?->collective_agreement_240h_enabled ?? false)
                    && $sessions->get($employee)?->flatten(1)->every(static fn (object $item): bool =>
                        in_array($item->sout_hazard_class, ['1', '2', '3.1', '3.2'], true))) ? 14400 : 7200,
            ] + $amounts], ['company_id', 'user_id', 'calendar_year'], [
                'annual_cap_minutes', 'overtime_150_minutes', 'overtime_200_minutes',
            ]);
        }

        return $rows;
    }

    private function record(Connection $db, string $company, string $employee, int $year): ?object
    {
        return AttendanceRepository::table($db, 'overtime_ytd_ledger', $company)
            ->where(['user_id' => $employee, 'calendar_year' => $year])->first();
    }
}
