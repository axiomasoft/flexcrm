<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Attendance\Application\Actions;

use Closure;
use DateTimeImmutable;
use DateTimeZone;
use FlexCMS\Kernel\Identifiers\UuidV7;
use FlexCMS\Kernel\Problem\DomainProblem;
use FlexCMS\Kernel\Problem\ProblemCategory;
use FlexCrm\Modules\Attendance\Application\Services\TkRfHolidayRuleService;
use FlexCrm\Modules\Attendance\Domain\Contracts\DayOverrideRepository;
use FlexCrm\Modules\Attendance\Domain\Entities\DayOverride;
use FlexCrm\Modules\Attendance\Domain\ValueObjects\WorkMinutes;
use FlexCMS\Sdk\Attributes\ExposeMcp;
use FlexCMS\Sdk\Attributes\ExposeRest;
use FlexCMS\Sdk\Attributes\ExposeWire;
use FlexCMS\Sdk\Attributes\FromRoute;
use FlexCMS\Sdk\Attributes\HitlPolicy;
use FlexCMS\Sdk\Attributes\HttpMethod;
use FlexCMS\Sdk\Attributes\IdempotencyPolicy;
use FlexCMS\Sdk\Attributes\Operation;
use FlexCMS\Sdk\Attributes\RequiresEntitlement;
use FlexCMS\Sdk\Attributes\RequiresPermission;
use FlexCMS\Sdk\Operations\OperationContext;

final readonly class ApproveTimeCorrectionInput
{
    public function __construct(
        #[FromRoute('correctionId')]
        public string $correctionId,
        public string $employeeId,
        public string $workDate,
        public int $approvedWorkedMinutes,
    ) {}
}

final readonly class ApproveTimeCorrectionOutput
{
    public function __construct(
        public string $correctionId,
        public string $employeeId,
        public int $approvedWorkedMinutes,
        public string $status,
    ) {}
}

#[Operation(
    id: 'attendance.corrections.approve',
    mutation: true,
    idempotency: IdempotencyPolicy::REQUIRED_JCS_24H,
    hitl: HitlPolicy::REQUIRED_CONFIRMATION_GATE,
    summary: 'Approve an employee time correction request under ConfirmationGate HITL',
)]
#[ExposeRest(method: HttpMethod::POST, path: '/api/v1/attendance/corrections/{correctionId}/approve')]
#[ExposeWire(path: '/internal/v1/attendance/corrections/approve', allowedCallers: ['crm', 'ai'], mutation: true)]
#[ExposeMcp(
    name: 'attendance_approve_correction',
    description: 'Approve a requested workday time correction (requires at1: ConfirmationGate ticket).',
    readOnlyHint: false,
    destructiveHint: false,
    idempotentHint: true,
)]
#[RequiresEntitlement(appSlot: 'app:attendance', featureKey: 'attendance.core.enabled', requiresUserSeat: true)]
#[RequiresPermission('attendance.correction.approve', resourceParam: 'correctionId')]
final readonly class ApproveTimeCorrectionAction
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
    public function execute(ApproveTimeCorrectionInput $in, OperationContext $ctx): ApproveTimeCorrectionOutput
    {
        TkRfHolidayRuleService::assertAttendanceSeat($ctx, $this->seatVerifier);

        if ($ctx->idempotencyKey === null || ! str_starts_with($ctx->idempotencyKey, 'at1:')) {
            throw new DomainProblem(
                category: ProblemCategory::PreconditionFailed,
                errorCode: 'attendance.confirmation_required',
                detail: 'Approving a time correction requires a ConfirmationGate ticket (at1:).',
                httpStatusOverride: 428,
                legacyCode: 'confirmation_required',
            );
        }

        $companyId = $ctx->activeScopeId?->value ?? throw new DomainProblem(
            category: ProblemCategory::Authorization,
            errorCode: 'attendance.active_company_required',
            detail: 'Approving a time correction requires an active company.',
        );

        $minutes = WorkMinutes::fromInt($in->approvedWorkedMinutes);
        $workDate = new DateTimeImmutable($in->workDate, new DateTimeZone('UTC'));
        $employeeId = strtolower(trim($in->employeeId));

        $saved = $this->overrides->upsert(new DayOverride(
            id: UuidV7::generate(),
            companyId: $companyId,
            employeeMemberId: $employeeId,
            workDate: $workDate,
            t13Code: 'Я/01',
            workedMinutes: $minutes,
            note: 'approved_correction:'.$in->correctionId,
        ));

        if ($this->outboxPublisher !== null) {
            ($this->outboxPublisher)('attendance.correction.approved.v1', $in->correctionId, [
                'correction_id' => $in->correctionId,
                'override_id' => $saved->id,
                'employee_id' => $saved->employeeMemberId,
                'approved_worked_minutes' => $saved->workedMinutes->minutes,
            ], $ctx);
        }

        return new ApproveTimeCorrectionOutput(
            correctionId: $in->correctionId,
            employeeId: $saved->employeeMemberId,
            approvedWorkedMinutes: $saved->workedMinutes->minutes,
            status: 'approved',
        );
    }
}
