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

final readonly class PauseWorkDayInput
{
    public function __construct(
        public string $workDate,
        public string $pauseKind = 'unpaid_meal_108',
    ) {}
}

final readonly class PauseWorkDayOutput
{
    public function __construct(
        public string $workDate,
        public string $pauseKind,
        public bool $paused,
    ) {}
}

#[Operation(
    id: 'attendance.day_sessions.pause',
    mutation: true,
    idempotency: IdempotencyPolicy::REQUIRED_JCS_24H,
    hitl: HitlPolicy::OPTIONAL_ELICITATION,
    summary: 'Pause the active workday session (art. 108/109 TK RF)',
)]
#[ExposeRest(method: HttpMethod::POST, path: '/api/v1/attendance/day-sessions/pause')]
#[ExposeWire(path: '/internal/v1/attendance/day-sessions/pause', allowedCallers: ['crm', 'ai'], mutation: true)]
#[ExposeMcp(
    name: 'attendance_pause_work_day',
    description: 'Pause the active workday session (unpaid_meal_108 or paid_special_109).',
    readOnlyHint: false,
    destructiveHint: false,
    idempotentHint: true,
)]
#[RequiresEntitlement(appSlot: 'app:attendance', featureKey: 'attendance.core.enabled', requiresUserSeat: true)]
#[RequiresPermission('attendance.day_session.record')]
final readonly class PauseWorkDayAction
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
    public function execute(PauseWorkDayInput $in, OperationContext $ctx): PauseWorkDayOutput
    {
        TkRfHolidayRuleService::assertAttendanceSeat($ctx, $this->seatVerifier);

        $companyId = $ctx->activeCompanyId?->value ?? throw new DomainProblem(
            category: ProblemCategory::Authorization,
            errorCode: 'attendance.active_company_required',
            detail: 'Pausing a work day requires an active company.',
        );

        if (! in_array($in->pauseKind, ['unpaid_meal_108', 'paid_special_109'], true)) {
            throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'attendance.invalid_pause_kind',
                detail: 'pauseKind must be unpaid_meal_108 or paid_special_109.',
            );
        }

        $workDate = new DateTimeImmutable($in->workDate, new DateTimeZone('UTC'));
        $id = UuidV7::generate();
        $saved = $this->overrides->upsert(new DayOverride(
            id: $id,
            companyId: $companyId,
            employeeMemberId: $ctx->actorUserId->value,
            workDate: $workDate,
            t13Code: 'Я/01',
            workedMinutes: WorkMinutes::zero(),
            note: 'paused:'.$in->pauseKind,
        ));

        if ($this->outboxPublisher !== null) {
            ($this->outboxPublisher)('attendance.day_session.paused.v1', $saved->id, [
                'override_id' => $saved->id,
                'work_date' => $saved->workDate->format('Y-m-d'),
                'pause_kind' => $in->pauseKind,
            ], $ctx);
        }

        return new PauseWorkDayOutput(
            workDate: $saved->workDate->format('Y-m-d'),
            pauseKind: $in->pauseKind,
            paused: true,
        );
    }
}
