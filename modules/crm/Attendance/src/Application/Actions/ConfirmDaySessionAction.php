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
use FlexCrm\Modules\Attendance\Domain\Contracts\DayOverrideRepository;
use FlexCrm\Modules\Attendance\Domain\Entities\DayOverride;
use FlexCrm\Modules\Attendance\Domain\ValueObjects\WorkMinutes;
use FlexCrm\Sdk\Attributes\ExposeMcp;
use FlexCrm\Sdk\Attributes\ExposeRest;
use FlexCrm\Sdk\Attributes\ExposeWire;
use FlexCrm\Sdk\Attributes\FromRoute;
use FlexCrm\Sdk\Attributes\HitlPolicy;
use FlexCrm\Sdk\Attributes\HttpMethod;
use FlexCrm\Sdk\Attributes\IdempotencyPolicy;
use FlexCrm\Sdk\Attributes\Operation;
use FlexCrm\Sdk\Attributes\RequiresEntitlement;
use FlexCrm\Sdk\Attributes\RequiresPermission;
use FlexCrm\Sdk\Operations\OperationContext;

final readonly class ConfirmDaySessionInput
{
    public function __construct(
        #[FromRoute('sessionId')]
        public string $sessionId,
        public string $employeeId,
        public string $workDate,
        public int $confirmedWorkedMinutes,
    ) {}
}

final readonly class ConfirmDaySessionOutput
{
    public function __construct(
        public string $sessionId,
        public string $employeeId,
        public int $confirmedWorkedMinutes,
        public string $status,
    ) {}
}

#[Operation(
    id: 'attendance.day_sessions.confirm',
    mutation: true,
    idempotency: IdempotencyPolicy::REQUIRED_JCS_24H,
    hitl: HitlPolicy::REQUIRED_CONFIRMATION_GATE,
    summary: 'Confirm an employee workday session under ConfirmationGate HITL',
)]
#[ExposeRest(method: HttpMethod::POST, path: '/api/v1/attendance/day-sessions/{sessionId}/confirm')]
#[ExposeWire(path: '/internal/v1/attendance/day-sessions/confirm', allowedCallers: ['crm', 'ai'], mutation: true)]
#[ExposeMcp(
    name: 'attendance_confirm_day_session',
    description: 'Confirm an employee workday session (requires at1: ConfirmationGate ticket).',
    readOnlyHint: false,
    destructiveHint: false,
    idempotentHint: true,
)]
#[RequiresEntitlement(appSlot: 'app:attendance', featureKey: 'attendance.core.enabled', requiresUserSeat: true)]
#[RequiresPermission('attendance.day_session.confirm', resourceParam: 'sessionId')]
final readonly class ConfirmDaySessionAction
{
    /**
     * @param (Closure(string, string, array<string, mixed>, OperationContext): void)|null $outboxPublisher
     * @param (Closure(OperationContext): bool)|null $seatVerifier
     */
    public function __construct(
        private DayOverrideRepository $overrides,
        private ?Closure $outboxPublisher = null,
        private ?Closure $seatVerifier = null,
    ) {}

    #[\NoDiscard]
    public function execute(ConfirmDaySessionInput $in, OperationContext $ctx): ConfirmDaySessionOutput
    {
        TkRfHolidayRuleService::assertAttendanceSeat($ctx, $this->seatVerifier);

        if ($ctx->idempotencyKey === null || ! str_starts_with($ctx->idempotencyKey, 'at1:')) {
            throw new DomainProblem(
                category: ProblemCategory::PreconditionFailed,
                errorCode: 'attendance.confirmation_required',
                detail: 'Confirming a workday session requires a ConfirmationGate ticket (at1:).',
                httpStatusOverride: 428,
                legacyCode: 'confirmation_required',
            );
        }

        $companyId = $ctx->activeCompanyId?->value ?? throw new DomainProblem(
            category: ProblemCategory::Authorization,
            errorCode: 'attendance.active_company_required',
            detail: 'Confirming a workday session requires an active company.',
        );

        $minutes = WorkMinutes::fromInt($in->confirmedWorkedMinutes);
        $workDate = new DateTimeImmutable($in->workDate, new DateTimeZone('UTC'));
        $employeeId = strtolower(trim($in->employeeId));

        $saved = $this->overrides->upsert(new DayOverride(
            id: UuidV7::generate(),
            companyId: $companyId,
            employeeMemberId: $employeeId,
            workDate: $workDate,
            t13Code: 'Я/01',
            workedMinutes: $minutes,
            note: 'confirmed:'.$in->sessionId,
        ));

        if ($this->outboxPublisher !== null) {
            ($this->outboxPublisher)('attendance.day_session.confirmed.v1', $in->sessionId, [
                'session_id' => $in->sessionId,
                'override_id' => $saved->id,
                'employee_id' => $saved->employeeMemberId,
                'confirmed_worked_minutes' => $saved->workedMinutes->minutes,
            ], $ctx);
        }

        return new ConfirmDaySessionOutput(
            sessionId: $in->sessionId,
            employeeId: $saved->employeeMemberId,
            confirmedWorkedMinutes: $saved->workedMinutes->minutes,
            status: 'confirmed',
        );
    }
}
