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
use FlexCrm\Modules\Attendance\Domain\Contracts\AbsenceRequestRepository;
use FlexCrm\Modules\Attendance\Domain\Contracts\DayOverrideRepository;
use FlexCrm\Modules\Attendance\Domain\Contracts\TimesheetRepository;
use FlexCrm\Modules\Attendance\Domain\Entities\AbsenceRequest;
use FlexCrm\Modules\Attendance\Domain\Entities\DayOverride;
use FlexCrm\Modules\Attendance\Domain\Contracts\WorkCalendarReader;
use FlexCrm\Modules\Attendance\Domain\ValueObjects\T13FormColumns;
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

final readonly class PreviewT13SummaryInput
{
    public function __construct(
        #[FromQuery('periodMonth')]
        public string $periodMonth,
        #[FromQuery('dailyStandardMinutes')]
        public int $dailyStandardMinutes = 480,
    ) {}
}

final readonly class PreviewT13SummaryOutput
{
    /**
     * @param list<T13FormColumns> $rows
     */
    public function __construct(
        public string $periodId,
        public string $periodMonth,
        public string $periodStatus,
        public array $rows,
    ) {}
}

#[Operation(
    id: 'attendance.t13.preview_summary',
    mutation: false,
    idempotency: IdempotencyPolicy::NONE,
    hitl: HitlPolicy::NONE,
    summary: 'Preview Form № Т-13 columns 1..13 for a monthly accounting period',
)]
#[ExposeRest(method: HttpMethod::GET, path: '/api/v1/attendance/t13/preview')]
#[ExposeWire(path: '/internal/v1/attendance/t13/preview-summary', allowedCallers: ['crm', 'ai'], mutation: false)]
#[ExposeMcp(
    name: 'attendance_preview_t13_summary',
    description: 'Preview Russian Form № Т-13 columns 1..13 in integer minutes with FLS masking on medical codes.',
    readOnlyHint: true,
    destructiveHint: false,
    idempotentHint: true,
)]
#[RequiresEntitlement(appSlot: 'app:attendance', featureKey: 'attendance.core.enabled', requiresUserSeat: true)]
#[RequiresPermission('attendance.timesheet.view_others')]
final readonly class PreviewT13SummaryQuery
{
    /**
     * @param (Closure(OperationContext): bool)|null $medicalCodeFlsResolver
     * @param (Closure(OperationContext): bool)|null $seatVerifier
     */
    public function __construct(
        private TimesheetRepository $timesheets,
        private AbsenceRequestRepository $absences,
        private DayOverrideRepository $overrides,
        private WorkCalendarReader $calendarReader,
        private DeviationTimesheetService $deviationService = new DeviationTimesheetService(),
        private ?Closure $medicalCodeFlsResolver = null,
        private ?Closure $seatVerifier = null,
    ) {}

    #[\NoDiscard]
    public function execute(PreviewT13SummaryInput $in, OperationContext $ctx): PreviewT13SummaryOutput
    {
        TkRfHolidayRuleService::assertAttendanceSeat($ctx, $this->seatVerifier);

        $companyId = $ctx->activeCompanyId?->value ?? throw new DomainProblem(
            category: ProblemCategory::Authorization,
            errorCode: 'attendance.active_company_required',
            detail: 'Previewing Form T-13 requires an active company.',
        );

        $utc = new DateTimeZone('UTC');
        $monthStart = DateTimeImmutable::createFromFormat('!Y-m-d', $in->periodMonth, $utc);
        if ($monthStart === false) {
            throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'attendance.invalid_period_month',
                detail: 'periodMonth must be YYYY-MM-01.',
            );
        }

        $monthEnd = new DateTimeImmutable($monthStart->format('Y-m-t'), $utc);
        $calendarDays = $this->calendarReader->resolveRange($monthStart, $monthEnd, $ctx);
        $period = $this->timesheets->findOrCreatePeriod($companyId, $monthStart);
        $tsRows = $this->timesheets->listRowsForPeriod($companyId, $period->id);
        $canViewMedical = $this->medicalCodeFlsResolver !== null && ($this->medicalCodeFlsResolver)($ctx);
        // One company-range read per table. A query per employee is an N+1 on the T-13 page.
        $absencesByEmployee = self::groupAbsences($this->absences->listForCompanyInRange($companyId, $monthStart, $monthEnd));
        $overridesByEmployee = self::groupOverrides($this->overrides->listForCompanyInRange($companyId, $monthStart, $monthEnd));

        $t13Rows = [];
        $rowNum = 1;
        foreach ($tsRows as $tsRow) {
            $empAbsences = $absencesByEmployee[$tsRow->employeeMemberId] ?? [];
            $empOverrides = $overridesByEmployee[$tsRow->employeeMemberId] ?? [];
            $t13Rows[] = $this->deviationService->computeEmployeeT13Columns(
                rowNumber: $rowNum++,
                row: $tsRow,
                periodMonth: $monthStart,
                dailyStandardMinutes: $in->dailyStandardMinutes,
                calendarDays: $calendarDays,
                absences: $empAbsences,
                overrides: $empOverrides,
                canViewMedicalCode: $canViewMedical,
            );
        }

        return new PreviewT13SummaryOutput(
            periodId: $period->id,
            periodMonth: $period->periodMonth->format('Y-m-01'),
            periodStatus: $period->status,
            rows: $t13Rows,
        );
    }

    /**
     * @param list<AbsenceRequest> $absences
     * @return array<string, list<AbsenceRequest>>
     */
    private static function groupAbsences(array $absences): array
    {
        $grouped = [];
        foreach ($absences as $absence) {
            $grouped[$absence->employeeMemberId][] = $absence;
        }

        return $grouped;
    }

    /**
     * @param list<DayOverride> $overrides
     * @return array<string, list<DayOverride>>
     */
    private static function groupOverrides(array $overrides): array
    {
        $grouped = [];
        foreach ($overrides as $override) {
            $grouped[$override->employeeMemberId][] = $override;
        }

        return $grouped;
    }
}
