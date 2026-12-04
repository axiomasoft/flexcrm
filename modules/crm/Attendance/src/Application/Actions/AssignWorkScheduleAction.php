<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Attendance\Application\Actions;

use Closure;
use DateTimeImmutable;
use DateTimeZone;
use FlexChassis\Kernel\Identifiers\UuidV7;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Problem\ProblemCategory;
use FlexCrm\Modules\Attendance\Application\Services\TkRfHolidayRuleService;
use FlexCrm\Modules\Attendance\Domain\Contracts\ScheduleAssignmentRepository;
use FlexCrm\Modules\Attendance\Domain\Entities\EmployeeScheduleAssignment;
use FlexCrm\Sdk\Attributes\ExposeMcp;
use FlexCrm\Sdk\Attributes\ExposeRest;
use FlexCrm\Sdk\Attributes\ExposeWire;
use FlexCrm\Sdk\Attributes\HitlPolicy;
use FlexCrm\Sdk\Attributes\HttpMethod;
use FlexCrm\Sdk\Attributes\IdempotencyPolicy;
use FlexCrm\Sdk\Attributes\Operation;
use FlexCrm\Sdk\Attributes\RequiresEntitlement;
use FlexCrm\Sdk\Attributes\RequiresPermission;
use FlexCrm\Sdk\Operations\OperationContext;

final readonly class AssignWorkScheduleInput
{
    public function __construct(
        public string $employeeMemberId,
        public string $scheduleId,
        public string $effectiveFrom,
        public string $effectiveUntilExclusive,
    ) {}
}

final readonly class AssignWorkScheduleOutput
{
    public function __construct(
        public string $assignmentId,
        public string $employeeMemberId,
        public string $scheduleId,
        public string $effectivePeriodDateRange,
    ) {}
}

#[Operation(
    id: 'attendance.schedules.assign',
    mutation: true,
    idempotency: IdempotencyPolicy::REQUIRED_JCS_24H,
    hitl: HitlPolicy::REQUIRED_CONFIRMATION_GATE,
    summary: 'Assign a work schedule to an employee protected by PG 19 GiST EXCLUDE on DATERANGE',
)]
#[ExposeRest(method: HttpMethod::POST, path: '/api/v1/attendance/work-schedules/assign', successStatus: 201)]
#[ExposeWire(path: '/internal/v1/attendance/schedules/assign', allowedCallers: ['crm', 'ai'], mutation: true)]
#[ExposeMcp(
    name: 'attendance_assign_work_schedule',
    description: 'Assign a work schedule for a DATERANGE effective_period (requires at1: HITL; overlaps fail with 409 attendance.schedule_overlap).',
    readOnlyHint: false,
    destructiveHint: false,
    idempotentHint: true,
)]
#[RequiresEntitlement(appSlot: 'app:attendance', featureKey: 'attendance.core.enabled', requiresUserSeat: true)]
#[RequiresPermission('attendance.schedule.assign', resourceParam: 'employeeMemberId')]
final readonly class AssignWorkScheduleAction
{
    /**
     * @param (Closure(string, string, array<string, mixed>, OperationContext): void)|null $outboxPublisher
     * @param (Closure(OperationContext): bool)|null $seatVerifier
     */
    public function __construct(
        private ScheduleAssignmentRepository $assignments,
        private ?Closure $outboxPublisher = null,
        private ?Closure $seatVerifier = null,
    ) {}

    #[\NoDiscard]
    public function execute(AssignWorkScheduleInput $in, OperationContext $ctx): AssignWorkScheduleOutput
    {
        TkRfHolidayRuleService::assertAttendanceSeat($ctx, $this->seatVerifier);

        if ($ctx->idempotencyKey === null || ! str_starts_with($ctx->idempotencyKey, 'at1:')) {
            throw new DomainProblem(
                category: ProblemCategory::PreconditionFailed,
                errorCode: 'attendance.confirmation_required',
                detail: 'Assigning a work schedule requires a ConfirmationGate ticket (at1:).',
                httpStatusOverride: 428,
                legacyCode: 'confirmation_required',
            );
        }

        $companyId = $ctx->activeCompanyId?->value ?? throw new DomainProblem(
            category: ProblemCategory::Authorization,
            errorCode: 'attendance.active_company_required',
            detail: 'Assigning a work schedule requires an active company.',
        );

        $utc = new DateTimeZone('UTC');
        $from = DateTimeImmutable::createFromFormat('!Y-m-d', $in->effectiveFrom, $utc);
        $until = DateTimeImmutable::createFromFormat('!Y-m-d', $in->effectiveUntilExclusive, $utc);
        if ($from === false || $until === false || $from >= $until) {
            throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'attendance.invalid_effective_period',
                detail: 'effectiveFrom must be strictly before effectiveUntilExclusive (YYYY-MM-DD).',
            );
        }

        $assignment = new EmployeeScheduleAssignment(
            id: UuidV7::generate(),
            companyId: $companyId,
            employeeMemberId: strtolower(trim($in->employeeMemberId)),
            scheduleId: strtolower(trim($in->scheduleId)),
            effectiveFrom: $from,
            effectiveUntilExclusive: $until,
        );

        $saved = $this->assignments->assign($assignment);

        if ($this->outboxPublisher !== null) {
            ($this->outboxPublisher)('attendance.schedule.assigned.v1', $saved->id, [
                'assignment_id' => $saved->id,
                'employee_member_id' => $saved->employeeMemberId,
                'schedule_id' => $saved->scheduleId,
                'effective_period' => $saved->toPgDateRange(),
            ], $ctx);
        }

        return new AssignWorkScheduleOutput(
            assignmentId: $saved->id,
            employeeMemberId: $saved->employeeMemberId,
            scheduleId: $saved->scheduleId,
            effectivePeriodDateRange: $saved->toPgDateRange(),
        );
    }
}
