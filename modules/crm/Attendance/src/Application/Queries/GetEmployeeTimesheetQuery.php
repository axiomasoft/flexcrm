<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Attendance\Application\Queries;

use Closure;
use DateTimeImmutable;
use DateTimeZone;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Problem\ProblemCategory;
use FlexCrm\Modules\Attendance\Application\Services\DeviationTimesheetService;
use FlexCrm\Modules\Attendance\Application\Services\TkRfHolidayRuleService;
use FlexCrm\Modules\Attendance\Domain\Contracts\TimesheetRepository;
use FlexCrm\Sdk\Attributes\ExposeMcp;
use FlexCrm\Sdk\Attributes\ExposeRest;
use FlexCrm\Sdk\Attributes\ExposeWire;
use FlexCrm\Sdk\Attributes\FromQuery;
use FlexCrm\Sdk\Attributes\FromRoute;
use FlexCrm\Sdk\Attributes\HitlPolicy;
use FlexCrm\Sdk\Attributes\HttpMethod;
use FlexCrm\Sdk\Attributes\IdempotencyPolicy;
use FlexCrm\Sdk\Attributes\Operation;
use FlexCrm\Sdk\Attributes\RequiresEntitlement;
use FlexCrm\Sdk\Attributes\RequiresPermission;
use FlexCrm\Sdk\Operations\OperationContext;

final readonly class GetEmployeeTimesheetInput
{
    public function __construct(
        #[FromRoute('employeeId')]
        public string $employeeId,
        #[FromQuery('periodMonth')]
        public string $periodMonth,
        #[FromQuery('filterAbsenceCode')]
        public ?string $filterAbsenceCode = null,
        #[FromQuery('sortBy')]
        public ?string $sortBy = null,
    ) {}
}

final readonly class EmployeeAbsenceEntryItem
{
    public function __construct(
        public string $dateYmd,
        public string $code,
        public int $minutes,
    ) {}
}

final readonly class GetEmployeeTimesheetOutput
{
    /**
     * @param list<EmployeeAbsenceEntryItem> $absenceCodes
     * @param list<string> $_fls_masked_fields
     */
    public function __construct(
        public string $periodId,
        public string $periodMonth,
        public string $employeeId,
        public int $workedMinutes,
        public int $workedDays,
        public array $absenceCodes,
        public array $_fls_masked_fields,
    ) {}
}

#[Operation(
    id: 'attendance.timesheets.get_employee',
    mutation: false,
    idempotency: IdempotencyPolicy::NONE,
    hitl: HitlPolicy::NONE,
    summary: 'Get an employee timesheet with 4-contour FLS masking of medical codes (Б/19, Р/14)',
)]
#[ExposeRest(method: HttpMethod::GET, path: '/api/v1/attendance/timesheets/employees/{employeeId}')]
#[ExposeWire(path: '/internal/v1/attendance/timesheets/get-employee', allowedCallers: ['crm', 'ai'], mutation: false)]
#[ExposeMcp(
    name: 'attendance_get_employee_timesheet',
    description: 'Read an employee monthly timesheet; masks medical codes Б/19 and Р/14 without attendance.absence.view_medical_code.',
    readOnlyHint: true,
    destructiveHint: false,
    idempotentHint: true,
)]
#[RequiresEntitlement(appSlot: 'app:attendance', featureKey: 'attendance.core.enabled', requiresUserSeat: true)]
#[RequiresPermission('attendance.timesheet.view_others', resourceParam: 'employeeId')]
final readonly class GetEmployeeTimesheetQuery
{
    /**
     * @param (Closure(OperationContext): bool)|null $medicalCodeFlsResolver
     * @param (Closure(OperationContext): bool)|null $seatVerifier
     */
    public function __construct(
        private TimesheetRepository $timesheets,
        private DeviationTimesheetService $deviationService = new DeviationTimesheetService(),
        private ?Closure $medicalCodeFlsResolver = null,
        private ?Closure $seatVerifier = null,
    ) {}

    #[\NoDiscard]
    public function execute(GetEmployeeTimesheetInput $in, OperationContext $ctx): GetEmployeeTimesheetOutput
    {
        TkRfHolidayRuleService::assertAttendanceSeat($ctx, $this->seatVerifier);

        $companyId = $ctx->activeCompanyId?->value ?? throw new DomainProblem(
            category: ProblemCategory::Authorization,
            errorCode: 'attendance.active_company_required',
            detail: 'Reading employee timesheet requires an active company.',
        );

        $canViewMedical = $this->medicalCodeFlsResolver !== null
            ? ($this->medicalCodeFlsResolver)($ctx)
            : false;

        // 4-contour FLS anti-oracle guard: block filtering/sorting by protected medical codes
        $this->deviationService->assertFilterAndSortAllowed(
            $in->filterAbsenceCode,
            $in->sortBy,
            $canViewMedical,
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
        $employeeId = strtolower(trim($in->employeeId));
        $row = $this->timesheets->findRowForEmployee($companyId, $period->id, $employeeId);

        $maskedResult = $this->deviationService->maskAbsenceCodesForFls(
            $row?->absenceCodes ?? [],
            $canViewMedical,
        );

        $entries = [];
        foreach ($maskedResult['codes'] as $entry) {
            if ($in->filterAbsenceCode !== null && $entry['code'] !== $in->filterAbsenceCode) {
                continue;
            }
            $entries[] = new EmployeeAbsenceEntryItem(
                dateYmd: (string) $entry['date'],
                code: (string) $entry['code'],
                minutes: (int) $entry['minutes'],
            );
        }

        return new GetEmployeeTimesheetOutput(
            periodId: $period->id,
            periodMonth: $period->periodMonth->format('Y-m-01'),
            employeeId: $employeeId,
            workedMinutes: $row?->workedMinutes->minutes ?? 0,
            workedDays: $row?->workedDays ?? 0,
            absenceCodes: $entries,
            _fls_masked_fields: $maskedResult['masked_fields'],
        );
    }
}
