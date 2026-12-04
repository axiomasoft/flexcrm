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
use FlexCrm\Sdk\Attributes\HitlPolicy;
use FlexCrm\Sdk\Attributes\HttpMethod;
use FlexCrm\Sdk\Attributes\IdempotencyPolicy;
use FlexCrm\Sdk\Attributes\Operation;
use FlexCrm\Sdk\Attributes\RequiresEntitlement;
use FlexCrm\Sdk\Attributes\RequiresPermission;
use FlexCrm\Sdk\Operations\OperationContext;

final readonly class GetTeamAvailabilityInput
{
    public function __construct(
        #[FromQuery('periodMonth')]
        public string $periodMonth,
        #[FromQuery('filterAbsenceCode')]
        public ?string $filterAbsenceCode = null,
    ) {}
}

final readonly class TeamAvailabilityMemberItem
{
    /**
     * @param list<string> $_fls_masked_fields
     */
    public function __construct(
        public string $employeeId,
        public string $employeeFullName,
        public int $workedMinutes,
        public int $workedDays,
        public array $_fls_masked_fields,
    ) {}
}

final readonly class GetTeamAvailabilityOutput
{
    /**
     * @param list<TeamAvailabilityMemberItem> $members
     */
    public function __construct(
        public string $periodMonth,
        public array $members,
    ) {}
}

#[Operation(
    id: 'attendance.availability.get_team',
    mutation: false,
    idempotency: IdempotencyPolicy::NONE,
    hitl: HitlPolicy::NONE,
    summary: 'Get team availability overview with FLS medical-code redaction',
)]
#[ExposeRest(method: HttpMethod::GET, path: '/api/v1/attendance/team-availability')]
#[ExposeWire(path: '/internal/v1/attendance/availability/get-team', allowedCallers: ['crm', 'ai'], mutation: false)]
#[ExposeMcp(
    name: 'attendance_get_team_availability',
    description: 'View team attendance and availability for a month.',
    readOnlyHint: true,
    destructiveHint: false,
    idempotentHint: true,
)]
#[RequiresEntitlement(appSlot: 'app:attendance', featureKey: 'attendance.core.enabled', requiresUserSeat: true)]
#[RequiresPermission('attendance.timesheet.view_others')]
final readonly class GetTeamAvailabilityQuery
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
    public function execute(GetTeamAvailabilityInput $in, OperationContext $ctx): GetTeamAvailabilityOutput
    {
        TkRfHolidayRuleService::assertAttendanceSeat($ctx, $this->seatVerifier);

        $companyId = $ctx->activeCompanyId?->value ?? throw new DomainProblem(
            category: ProblemCategory::Authorization,
            errorCode: 'attendance.active_company_required',
            detail: 'Reading team availability requires an active company.',
        );

        $canViewMedical = $this->medicalCodeFlsResolver !== null && ($this->medicalCodeFlsResolver)($ctx);
        $this->deviationService->assertFilterAndSortAllowed($in->filterAbsenceCode, null, $canViewMedical);

        $month = DateTimeImmutable::createFromFormat('!Y-m-d', $in->periodMonth, new DateTimeZone('UTC'));
        if ($month === false) {
            throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'attendance.invalid_period_month',
                detail: 'periodMonth must be YYYY-MM-01.',
            );
        }

        $period = $this->timesheets->findOrCreatePeriod($companyId, $month);
        $rows = $this->timesheets->listRowsForPeriod($companyId, $period->id);

        $members = [];
        $filterCode = $in->filterAbsenceCode !== null ? trim($in->filterAbsenceCode) : null;
        foreach ($rows as $row) {
            $masked = $this->deviationService->maskAbsenceCodesForFls($row->absenceCodes, $canViewMedical);
            if ($filterCode !== null && $filterCode !== '') {
                $matched = false;
                foreach ($masked['codes'] as $entry) {
                    if (trim((string) $entry['code']) === $filterCode) {
                        $matched = true;
                        break;
                    }
                }
                if (! $matched) {
                    continue;
                }
            }
            $members[] = new TeamAvailabilityMemberItem(
                employeeId: $row->employeeMemberId,
                employeeFullName: $row->employeeFullName,
                workedMinutes: $row->workedMinutes->minutes,
                workedDays: $row->workedDays,
                _fls_masked_fields: $masked['masked_fields'],
            );
        }

        return new GetTeamAvailabilityOutput(
            periodMonth: $period->periodMonth->format('Y-m-01'),
            members: $members,
        );
    }
}
