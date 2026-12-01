<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Attendance\Application;

use DateTimeImmutable;
use FlexChassis\Wire\WireError;
use FlexCrm\Modules\Attendance\Contracts\AbsencePort;
use FlexCrm\Modules\Attendance\Contracts\AttendanceQueryPort;
use FlexCrm\Modules\Attendance\Domain\AbsenceArt124Splitter;
use FlexCrm\Modules\Attendance\Infrastructure\Eloquent\AttendanceRepository as Store;
use FlexCrm\Modules\Attendance\Infrastructure\Eloquent\TimesheetRepository;
use Illuminate\Database\Connection;
use Illuminate\Database\QueryException;

final readonly class AbsenceWorkflowHandler implements AbsencePort
{
    public function __construct(
        private AbsenceArt124Splitter $splitter,
        private AttendanceQueryPort $queries,
        private TimesheetRepository $timesheets,
    ) {}

    public function request(Connection $db, string $company, string $user, array $input): string
    {
        $start = new DateTimeImmutable($input['starts_on']);
        $end = new DateTimeImmutable($input['ends_before']);
        if ($end <= $start || $end > $start->modify('+366 days')) {
            throw new WireError('att.absence.invalid_period', 422, 'An absence must cover between 1 and 366 days.');
        }
        $this->assertOpen($db, $company, $start, $end);

        return $db->table('office_ops.att_absences')->insertGetId([
            'company_id' => $company, 'user_id' => $user, 'kind' => $input['kind'],
            'granularity' => $input['granularity'] ?? 'full_day',
            'period' => '['.$start->format('Y-m-d').','.$end->format('Y-m-d').')',
            'sick_leave_reason' => $input['sick_leave_reason'] ?? null, 'document_ref' => $input['document_ref'] ?? null,
        ], 'id');
    }

    public function pending(Connection $db, string $company, string $id): object
    {
        return Store::table($db, 'absences', $company)->where(['id' => $id, 'status' => 'requested'])
            ->selectRaw('*, lower(period) AS starts_on, upper(period) AS ends_before')->lockForUpdate()->first()
            ?? throw new WireError('att.absence.not_found', 404, 'The pending absence was not found.');
    }

    public function approve(Connection $db, string $company, string $id): array
    {
        $absence = $this->pending($db, $company, $id);
        $start = new DateTimeImmutable($absence->starts_on);
        $end = new DateTimeImmutable($absence->ends_before);
        $this->assertOpen($db, $company, $start, $end);
        try {
            $changes = $absence->sick_leave_reason === 'own_illness'
                ? $this->supersedeVacations($db, $absence, $start, $end)
                : ['parent_absence_id' => null, 'restored_days_credit' => 0];
            Store::table($db, 'absences', $company)->where('id', $id)->update(['status' => 'approved'] + $changes);
        } catch (QueryException $error) {
            if (($error->errorInfo[0] ?? null) === '23P01') {
                throw new WireError('att.absence.overlap', 409, 'An approved absence overlaps these dates.');
            }
            throw $error;
        }

        return ['id' => $id, 'status' => 'approved', 'restore_days' => $changes['restored_days_credit']];
    }

    public function reject(Connection $db, string $company, string $id): void
    {
        $this->pending($db, $company, $id);
        Store::table($db, 'absences', $company)->where('id', $id)->update(['status' => 'rejected']);
    }

    private function supersedeVacations(Connection $db, object $absence, DateTimeImmutable $start, DateTimeImmutable $end): array
    {
        $company = $absence->company_id;
        $vacations = Store::table($db, 'absences', $company)
            ->where(['user_id' => $absence->user_id, 'kind' => 'vacation', 'status' => 'approved'])
            ->whereRaw('period && ?::daterange', [$absence->period])
            ->selectRaw('*, lower(period) AS starts_on, upper(period) AS ends_before')->orderBy('id')->lockForUpdate()->get();
        $holidays = $this->queries->holidays($db, $company, $absence->starts_on, $absence->ends_before);
        $restored = 0;
        foreach ($vacations as $vacation) {
            $from = new DateTimeImmutable($vacation->starts_on);
            $until = new DateTimeImmutable($vacation->ends_before);
            $this->assertOpen($db, $company, $from, $until);
            $split = $this->splitter->split($from, $until, $start, $end, 'own_illness', $holidays);
            Store::table($db, 'absences', $company)->where('id', $vacation->id)
                ->update(['status' => 'superseded']);
            $restored += $split['restore_days'];
            foreach ($split['segments'] as [$kind, $segmentStart, $segmentEnd]) {
                if ($kind === 'vacation') {
                    $db->table('office_ops.att_absences')->insert([
                        'company_id' => $company, 'user_id' => $absence->user_id, 'kind' => $kind,
                        'period' => '['.$segmentStart->format('Y-m-d').','.$segmentEnd->format('Y-m-d').')',
                        'status' => 'approved', 'parent_absence_id' => $vacation->id, 'document_ref' => $vacation->document_ref,
                    ]);
                }
            }
        }

        return ['parent_absence_id' => $vacations->first()?->id, 'restored_days_credit' => $restored];
    }

    private function assertOpen(Connection $db, string $company, DateTimeImmutable $start, DateTimeImmutable $end): void
    {
        for ($month = $start->modify('first day of this month'); $month < $end; $month = $month->modify('+1 month')) {
            $this->timesheets->assertOpen($db, $company, $month->format('Y-m-d'));
        }
    }
}
