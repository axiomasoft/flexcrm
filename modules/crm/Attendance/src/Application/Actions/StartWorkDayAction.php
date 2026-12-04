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

final readonly class StartWorkDayInput
{
    public function __construct(
        public ?string $workDate = null,
        public ?string $note = null,
    ) {}
}

final readonly class StartWorkDayOutput
{
    public function __construct(
        public string $sessionId,
        public string $workDate,
        public string $status,
    ) {}
}

#[Operation(
    id: 'attendance.day_sessions.start',
    mutation: true,
    idempotency: IdempotencyPolicy::REQUIRED_JCS_24H,
    hitl: HitlPolicy::OPTIONAL_ELICITATION,
    summary: 'Start the employee workday session for the active company',
)]
#[ExposeRest(method: HttpMethod::POST, path: '/api/v1/attendance/day-sessions/start')]
#[ExposeWire(path: '/internal/v1/attendance/day-sessions/start', allowedCallers: ['crm', 'ai'], mutation: true)]
#[ExposeMcp(
    name: 'attendance_start_work_day',
    description: 'Start a workday session for the authenticated employee.',
    readOnlyHint: false,
    destructiveHint: false,
    idempotentHint: true,
)]
#[RequiresEntitlement(appSlot: 'app:attendance', featureKey: 'attendance.core.enabled', requiresUserSeat: true)]
#[RequiresPermission('attendance.day_session.record')]
final readonly class StartWorkDayAction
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
    public function execute(StartWorkDayInput $in, OperationContext $ctx): StartWorkDayOutput
    {
        TkRfHolidayRuleService::assertAttendanceSeat($ctx, $this->seatVerifier);

        $companyId = $ctx->activeCompanyId?->value ?? throw new DomainProblem(
            category: ProblemCategory::Authorization,
            errorCode: 'attendance.active_company_required',
            detail: 'Starting a work day requires an active company.',
        );

        $utc = new DateTimeZone('UTC');
        $workDate = $in->workDate !== null
            ? new DateTimeImmutable($in->workDate, $utc)
            : new DateTimeImmutable('today', $utc);

        $sessionId = UuidV7::generate();
        $saved = $this->overrides->upsert(new DayOverride(
            id: $sessionId,
            companyId: $companyId,
            employeeMemberId: $ctx->actorUserId->value,
            workDate: $workDate,
            t13Code: 'Я/01',
            workedMinutes: WorkMinutes::zero(),
            note: $in->note ?? 'started',
        ));

        if ($this->outboxPublisher !== null) {
            ($this->outboxPublisher)('attendance.day_session.started.v1', $saved->id, [
                'session_id' => $saved->id,
                'work_date' => $saved->workDate->format('Y-m-d'),
            ], $ctx);
        }

        return new StartWorkDayOutput(
            sessionId: $saved->id,
            workDate: $saved->workDate->format('Y-m-d'),
            status: 'open',
        );
    }
}
