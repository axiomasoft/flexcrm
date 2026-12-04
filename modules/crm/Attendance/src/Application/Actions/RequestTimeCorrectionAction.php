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
use FlexCrm\Sdk\Attributes\HitlPolicy;
use FlexCrm\Sdk\Attributes\HttpMethod;
use FlexCrm\Sdk\Attributes\IdempotencyPolicy;
use FlexCrm\Sdk\Attributes\Operation;
use FlexCrm\Sdk\Attributes\RequiresEntitlement;
use FlexCrm\Sdk\Attributes\RequiresPermission;
use FlexCrm\Sdk\Operations\OperationContext;

final readonly class RequestTimeCorrectionInput
{
    public function __construct(
        public string $workDate,
        public int $proposedWorkedMinutes,
        public string $reason,
    ) {}
}

final readonly class RequestTimeCorrectionOutput
{
    public function __construct(
        public string $correctionId,
        public string $workDate,
        public int $proposedWorkedMinutes,
        public string $status,
    ) {}
}

#[Operation(
    id: 'attendance.corrections.request',
    mutation: true,
    idempotency: IdempotencyPolicy::REQUIRED_JCS_24H,
    hitl: HitlPolicy::REQUIRED_CONFIRMATION_GATE,
    summary: 'Request a retroactive time correction under ConfirmationGate HITL',
)]
#[ExposeRest(method: HttpMethod::POST, path: '/api/v1/attendance/corrections', successStatus: 201)]
#[ExposeWire(path: '/internal/v1/attendance/corrections/request', allowedCallers: ['crm', 'ai'], mutation: true)]
#[ExposeMcp(
    name: 'attendance_request_correction',
    description: 'Request a time correction for a workday (requires at1: ConfirmationGate ticket).',
    readOnlyHint: false,
    destructiveHint: false,
    idempotentHint: true,
)]
#[RequiresEntitlement(appSlot: 'app:attendance', featureKey: 'attendance.core.enabled', requiresUserSeat: true)]
#[RequiresPermission('attendance.correction.request')]
final readonly class RequestTimeCorrectionAction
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
    public function execute(RequestTimeCorrectionInput $in, OperationContext $ctx): RequestTimeCorrectionOutput
    {
        TkRfHolidayRuleService::assertAttendanceSeat($ctx, $this->seatVerifier);

        if ($ctx->idempotencyKey === null || ! str_starts_with($ctx->idempotencyKey, 'at1:')) {
            throw new DomainProblem(
                category: ProblemCategory::PreconditionFailed,
                errorCode: 'attendance.confirmation_required',
                detail: 'Requesting a time correction requires a ConfirmationGate ticket (at1:).',
                httpStatusOverride: 428,
                legacyCode: 'confirmation_required',
            );
        }

        $companyId = $ctx->activeCompanyId?->value ?? throw new DomainProblem(
            category: ProblemCategory::Authorization,
            errorCode: 'attendance.active_company_required',
            detail: 'Requesting a time correction requires an active company.',
        );

        $minutes = WorkMinutes::fromInt($in->proposedWorkedMinutes);
        $workDate = new DateTimeImmutable($in->workDate, new DateTimeZone('UTC'));
        $id = UuidV7::generate();

        $saved = $this->overrides->upsert(new DayOverride(
            id: $id,
            companyId: $companyId,
            employeeMemberId: $ctx->actorUserId->value,
            workDate: $workDate,
            t13Code: 'PENDING_CORRECTION',
            workedMinutes: $minutes,
            note: $in->reason,
        ));

        if ($this->outboxPublisher !== null) {
            ($this->outboxPublisher)('attendance.correction.requested.v1', $saved->id, [
                'correction_id' => $saved->id,
                'work_date' => $saved->workDate->format('Y-m-d'),
                'proposed_worked_minutes' => $saved->workedMinutes->minutes,
            ], $ctx);
        }

        return new RequestTimeCorrectionOutput(
            correctionId: $saved->id,
            workDate: $saved->workDate->format('Y-m-d'),
            proposedWorkedMinutes: $saved->workedMinutes->minutes,
            status: 'requested',
        );
    }
}
