<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Attendance\Application\Actions;

use Closure;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Problem\ProblemCategory;
use FlexCrm\Modules\Attendance\Application\Services\TkRfHolidayRuleService;
use FlexCrm\Modules\Attendance\Domain\Contracts\AbsenceRequestRepository;
use FlexCrm\Modules\Attendance\Domain\Entities\AbsenceRequest;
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

final readonly class ApproveAbsenceInput
{
    public function __construct(
        #[FromRoute('absenceId')]
        public string $absenceId,
        public string $decision = 'approved',
    ) {}
}

final readonly class ApproveAbsenceOutput
{
    public function __construct(
        public string $absenceId,
        public string $status,
        public string $t13Code,
    ) {}
}

#[Operation(
    id: 'attendance.absences.approve',
    mutation: true,
    idempotency: IdempotencyPolicy::REQUIRED_JCS_24H,
    hitl: HitlPolicy::REQUIRED_CONFIRMATION_GATE,
    summary: 'Approve or reject an employee absence request under ConfirmationGate HITL',
)]
#[ExposeRest(method: HttpMethod::POST, path: '/api/v1/attendance/absences/{absenceId}/approve')]
#[ExposeWire(path: '/internal/v1/attendance/absences/approve', allowedCallers: ['crm', 'ai'], mutation: true)]
#[ExposeMcp(
    name: 'attendance_approve_absence',
    description: 'Approve or reject an employee absence request (requires at1: ConfirmationGate ticket).',
    readOnlyHint: false,
    destructiveHint: false,
    idempotentHint: true,
)]
#[RequiresEntitlement(appSlot: 'app:attendance', featureKey: 'attendance.core.enabled', requiresUserSeat: true)]
#[RequiresPermission('attendance.absence.approve', resourceParam: 'absenceId')]
final readonly class ApproveAbsenceAction
{
    /**
     * @param (Closure(string, string, array<string, mixed>, OperationContext): void)|null $outboxPublisher
     * @param (Closure(OperationContext): bool)|null $seatVerifier
     */
    public function __construct(
        private AbsenceRequestRepository $absences,
        private ?Closure $outboxPublisher = null,
        private ?Closure $seatVerifier = null,
    ) {}

    #[\NoDiscard]
    public function execute(ApproveAbsenceInput $in, OperationContext $ctx): ApproveAbsenceOutput
    {
        TkRfHolidayRuleService::assertAttendanceSeat($ctx, $this->seatVerifier);

        if ($ctx->idempotencyKey === null || ! str_starts_with($ctx->idempotencyKey, 'at1:')) {
            throw new DomainProblem(
                category: ProblemCategory::PreconditionFailed,
                errorCode: 'attendance.confirmation_required',
                detail: 'Approving an absence requires a ConfirmationGate ticket (at1:).',
                httpStatusOverride: 428,
                legacyCode: 'confirmation_required',
            );
        }

        $companyId = $ctx->activeCompanyId?->value ?? throw new DomainProblem(
            category: ProblemCategory::Authorization,
            errorCode: 'attendance.active_company_required',
            detail: 'Approving an absence requires an active company.',
        );

        $decision = strtolower(trim($in->decision));
        if (! in_array($decision, ['approved', 'rejected'], true)) {
            throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'attendance.invalid_decision',
                detail: 'decision must be approved or rejected.',
            );
        }

        $existing = $this->absences->findById($companyId, strtolower(trim($in->absenceId)), forUpdate: true)
            ?? throw new DomainProblem(
                category: ProblemCategory::NotFound,
                errorCode: 'attendance.absence_not_found',
                detail: 'Absence request was not found.',
            );

        $saved = $this->absences->save(new AbsenceRequest(
            id: $existing->id,
            companyId: $existing->companyId,
            employeeMemberId: $existing->employeeMemberId,
            kind: $existing->kind,
            t13Code: $existing->t13Code,
            startsOn: $existing->startsOn,
            endsOnExclusive: $existing->endsOnExclusive,
            status: $decision,
            reason: $existing->reason,
            version: $existing->version + 1,
        ));

        if ($this->outboxPublisher !== null) {
            ($this->outboxPublisher)('attendance.absence.approved.v1', $saved->id, [
                'absence_id' => $saved->id,
                'status' => $saved->status,
            ], $ctx);
        }

        return new ApproveAbsenceOutput(
            absenceId: $saved->id,
            status: $saved->status,
            t13Code: $saved->t13Code,
        );
    }
}
