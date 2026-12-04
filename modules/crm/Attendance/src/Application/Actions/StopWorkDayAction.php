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

final readonly class StopWorkDayInput
{
    public function __construct(
        public string $workDate,
        public int $workedMinutes,
    ) {}
}

final readonly class StopWorkDayOutput
{
    public function __construct(
        public string $workDate,
        public int $workedMinutes,
        public string $status,
    ) {}
}

#[Operation(
    id: 'attendance.day_sessions.stop',
    mutation: true,
    idempotency: IdempotencyPolicy::REQUIRED_JCS_24H,
    hitl: HitlPolicy::OPTIONAL_ELICITATION,
    summary: 'Stop the employee workday session and record integer worked minutes',
)]
#[ExposeRest(method: HttpMethod::POST, path: '/api/v1/attendance/day-sessions/stop')]
#[ExposeWire(path: '/internal/v1/attendance/day-sessions/stop', allowedCallers: ['crm', 'ai'], mutation: true)]
#[ExposeMcp(
    name: 'attendance_stop_work_day',
    description: 'Stop the workday session and record worked duration in integer minutes.',
    readOnlyHint: false,
    destructiveHint: false,
    idempotentHint: true,
)]
#[RequiresEntitlement(appSlot: 'app:attendance', featureKey: 'attendance.core.enabled', requiresUserSeat: true)]
#[RequiresPermission('attendance.day_session.record')]
final readonly class StopWorkDayAction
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
    public function execute(StopWorkDayInput $in, OperationContext $ctx): StopWorkDayOutput
    {
        TkRfHolidayRuleService::assertAttendanceSeat($ctx, $this->seatVerifier);

        $companyId = $ctx->activeCompanyId?->value ?? throw new DomainProblem(
            category: ProblemCategory::Authorization,
            errorCode: 'attendance.active_company_required',
            detail: 'Stopping a work day requires an active company.',
        );

        $minutes = WorkMinutes::fromInt($in->workedMinutes);
        $workDate = new DateTimeImmutable($in->workDate, new DateTimeZone('UTC'));
        $id = UuidV7::generate();

        $saved = $this->overrides->upsert(new DayOverride(
            id: $id,
            companyId: $companyId,
            employeeMemberId: $ctx->actorUserId->value,
            workDate: $workDate,
            t13Code: 'Я/01',
            workedMinutes: $minutes,
            note: 'stopped',
        ));

        if ($this->outboxPublisher !== null) {
            ($this->outboxPublisher)('attendance.day_session.stopped.v1', $saved->id, [
                'override_id' => $saved->id,
                'work_date' => $saved->workDate->format('Y-m-d'),
                'worked_minutes' => $saved->workedMinutes->minutes,
            ], $ctx);
        }

        return new StopWorkDayOutput(
            workDate: $saved->workDate->format('Y-m-d'),
            workedMinutes: $saved->workedMinutes->minutes,
            status: 'pending_confirmation',
        );
    }
}
