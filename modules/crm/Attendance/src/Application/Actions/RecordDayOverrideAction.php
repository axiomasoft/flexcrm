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

final readonly class RecordDayOverrideInput
{
    public function __construct(
        public string $employeeMemberId,
        public string $workDate,
        public string $t13Code,
        public int $workedMinutes,
        public ?string $note = null,
    ) {}
}

final readonly class RecordDayOverrideOutput
{
    public function __construct(
        public string $overrideId,
        public string $employeeMemberId,
        public string $workDate,
        public string $t13Code,
        public int $workedMinutes,
    ) {}
}

#[Operation(
    id: 'attendance.overrides.record',
    mutation: true,
    idempotency: IdempotencyPolicy::REQUIRED_JCS_24H,
    hitl: HitlPolicy::REQUIRED_CONFIRMATION_GATE,
    summary: 'Record a manual T-13 day override in integer minutes under ConfirmationGate HITL',
)]
#[ExposeRest(method: HttpMethod::POST, path: '/api/v1/attendance/day-overrides', successStatus: 201)]
#[ExposeWire(path: '/internal/v1/attendance/overrides/record', allowedCallers: ['crm', 'ai'], mutation: true)]
#[ExposeMcp(
    name: 'attendance_record_day_override',
    description: 'Record a manual T-13 day code and integer work minutes override (requires at1: ConfirmationGate ticket).',
    readOnlyHint: false,
    destructiveHint: false,
    idempotentHint: true,
)]
#[RequiresEntitlement(appSlot: 'app:attendance', featureKey: 'attendance.core.enabled', requiresUserSeat: true)]
#[RequiresPermission('attendance.override.record', resourceParam: 'employeeMemberId')]
final readonly class RecordDayOverrideAction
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
    public function execute(RecordDayOverrideInput $in, OperationContext $ctx): RecordDayOverrideOutput
    {
        TkRfHolidayRuleService::assertAttendanceSeat($ctx, $this->seatVerifier);

        if ($ctx->idempotencyKey === null || ! str_starts_with($ctx->idempotencyKey, 'at1:')) {
            throw new DomainProblem(
                category: ProblemCategory::PreconditionFailed,
                errorCode: 'attendance.confirmation_required',
                detail: 'Recording a day override requires a ConfirmationGate ticket (at1:).',
                httpStatusOverride: 428,
                legacyCode: 'confirmation_required',
            );
        }

        $companyId = $ctx->activeCompanyId?->value ?? throw new DomainProblem(
            category: ProblemCategory::Authorization,
            errorCode: 'attendance.active_company_required',
            detail: 'Recording a day override requires an active company.',
        );

        $workDate = DateTimeImmutable::createFromFormat('!Y-m-d', $in->workDate, new DateTimeZone('UTC'));
        if ($workDate === false) {
            throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'attendance.invalid_work_date',
                detail: 'workDate must be YYYY-MM-DD.',
            );
        }

        $minutes = WorkMinutes::fromInt($in->workedMinutes);
        $override = new DayOverride(
            id: UuidV7::generate(),
            companyId: $companyId,
            employeeMemberId: strtolower(trim($in->employeeMemberId)),
            workDate: $workDate,
            t13Code: trim($in->t13Code),
            workedMinutes: $minutes,
            note: $in->note,
        );

        $saved = $this->overrides->upsert($override);

        if ($this->outboxPublisher !== null) {
            ($this->outboxPublisher)('attendance.override.recorded.v1', $saved->id, [
                'override_id' => $saved->id,
                'employee_member_id' => $saved->employeeMemberId,
                'work_date' => $saved->workDate->format('Y-m-d'),
                't13_code' => $saved->t13Code,
                'worked_minutes' => $saved->workedMinutes->minutes,
            ], $ctx);
        }

        return new RecordDayOverrideOutput(
            overrideId: $saved->id,
            employeeMemberId: $saved->employeeMemberId,
            workDate: $saved->workDate->format('Y-m-d'),
            t13Code: $saved->t13Code,
            workedMinutes: $saved->workedMinutes->minutes,
        );
    }
}
