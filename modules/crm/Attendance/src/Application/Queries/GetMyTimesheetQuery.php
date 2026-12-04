<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Attendance\Application\Queries;

use Closure;
use DateTimeImmutable;
use DateTimeZone;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Problem\ProblemCategory;
use FlexCrm\Modules\Attendance\Application\Services\TkRfHolidayRuleService;
use FlexCrm\Modules\Attendance\Domain\Contracts\TimesheetRepository;
use FlexCrm\Sdk\Attributes\ExposeMcp;
use FlexCrm\Sdk\Attributes\ExposeRest;
use FlexCrm\Sdk\Attributes\ExposeWire;
use FlexCrm\Sdk\Attributes\FromQuery;
use FlexCrm\Sdk\Attributes\HitlPolicy;
use FlexCrm\Sdk\Attributes\HttpMethod;
use FlexCrm\Sdk\Attributes\IdempotencyPolicy;
use FlexCrm\Sdk\Attributes\Operation;
use FlexCrm\Sdk\Attributes\RequiresEntitlement;
use FlexCrm\Sdk\Attributes\RequiresPermission;
use FlexCrm\Sdk\Operations\OperationContext;

final readonly class GetMyTimesheetInput
{
    public function __construct(
        #[FromQuery('periodMonth')]
        public string $periodMonth,
    ) {}
}

final readonly class AbsenceCodeEntryItem
{
    public function __construct(
        public string $dateYmd,
        public string $code,
        public int $minutes,
    ) {}
}

final readonly class GetMyTimesheetOutput
{
    /**
     * @param list<AbsenceCodeEntryItem> $absenceCodes
     */
    public function __construct(
        public string $periodId,
        public string $periodMonth,
        public string $periodStatus,
        public string $employeeMemberId,
        public int $workedMinutes,
        public int $workedDays,
        public array $absenceCodes,
    ) {}
}

#[Operation(
    id: 'attendance.timesheets.get_own',
    mutation: false,
    idempotency: IdempotencyPolicy::NONE,
    hitl: HitlPolicy::NONE,
    summary: 'Get the authenticated employee timesheet for a month',
)]
#[ExposeRest(method: HttpMethod::GET, path: '/api/v1/attendance/timesheets/me')]
#[ExposeWire(path: '/internal/v1/attendance/timesheets/get-own', allowedCallers: ['crm', 'ai'], mutation: false)]
#[ExposeMcp(
    name: 'attendance_get_my_timesheet',
    description: 'Get the current employee monthly timesheet in integer minutes.',
    readOnlyHint: true,
    destructiveHint: false,
    idempotentHint: true,
)]
#[RequiresEntitlement(appSlot: 'app:attendance', featureKey: 'attendance.core.enabled', requiresUserSeat: true)]
#[RequiresPermission('attendance.timesheet.view_own')]
final readonly class GetMyTimesheetQuery
{
    /**
     * @param (Closure(OperationContext): bool)|null $seatVerifier
     */
    public function __construct(
        private TimesheetRepository $timesheets,
        private ?Closure $seatVerifier = null,
    ) {}

    #[\NoDiscard]
    public function execute(GetMyTimesheetInput $in, OperationContext $ctx): GetMyTimesheetOutput
    {
        TkRfHolidayRuleService::assertAttendanceSeat($ctx, $this->seatVerifier);

        $companyId = $ctx->activeCompanyId?->value ?? throw new DomainProblem(
            category: ProblemCategory::Authorization,
            errorCode: 'attendance.active_company_required',
            detail: 'Reading own timesheet requires an active company.',
        );

        $month = DateTimeImmutable::createFromFormat('!Y-m-d', $in->periodMonth, new DateTimeZone('UTC'));
        if ($month === false) {
            throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'attendance.invalid_period_month',
                detail: 'periodMonth must be YYYY-MM-01.',
            );
        }

        $period = $this->timesheets->findOrCreatePeriod($companyId, $month);
        $row = $this->timesheets->findRowForEmployee($companyId, $period->id, $ctx->actorUserId->value);

        $entries = [];
        if ($row !== null) {
            foreach ($row->absenceCodes as $entry) {
                $entries[] = new AbsenceCodeEntryItem(
                    dateYmd: (string) $entry['date'],
                    code: (string) $entry['code'],
                    minutes: (int) $entry['minutes'],
                );
            }
        }

        return new GetMyTimesheetOutput(
            periodId: $period->id,
            periodMonth: $period->periodMonth->format('Y-m-01'),
            periodStatus: $period->status,
            employeeMemberId: $ctx->actorUserId->value,
            workedMinutes: $row?->workedMinutes->minutes ?? 0,
            workedDays: $row?->workedDays ?? 0,
            absenceCodes: $entries,
        );
    }
}
