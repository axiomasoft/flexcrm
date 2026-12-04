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
use FlexCrm\Modules\Attendance\Domain\Contracts\AbsenceRequestRepository;
use FlexCrm\Modules\Attendance\Domain\Entities\AbsenceRequest;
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

final readonly class RequestAbsenceInput
{
    public function __construct(
        public string $kind,
        public string $startsOn,
        public string $endsOnExclusive,
        public ?string $reason = null,
    ) {}
}

final readonly class RequestAbsenceOutput
{
    public function __construct(
        public string $absenceId,
        public string $kind,
        public string $t13Code,
        public string $status,
    ) {}
}

#[Operation(
    id: 'attendance.absences.request',
    mutation: true,
    idempotency: IdempotencyPolicy::REQUIRED_JCS_24H,
    hitl: HitlPolicy::OPTIONAL_ELICITATION,
    summary: 'Submit an employee absence request (vacation ОТ/09, sick leave Б/19, maternity Р/14, etc.)',
)]
#[ExposeRest(method: HttpMethod::POST, path: '/api/v1/attendance/absences', successStatus: 201)]
#[ExposeWire(path: '/internal/v1/attendance/absences/request', allowedCallers: ['crm', 'ai'], mutation: true)]
#[ExposeMcp(
    name: 'attendance_request_absence',
    description: 'Submit an absence request mapped to canonical T-13 codes (ОТ/09, Б/19, Р/14, ДО/16, К/06).',
    readOnlyHint: false,
    destructiveHint: false,
    idempotentHint: true,
)]
#[RequiresEntitlement(appSlot: 'app:attendance', featureKey: 'attendance.core.enabled', requiresUserSeat: true)]
#[RequiresPermission('attendance.absence.request')]
final readonly class RequestAbsenceAction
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
    public function execute(RequestAbsenceInput $in, OperationContext $ctx): RequestAbsenceOutput
    {
        TkRfHolidayRuleService::assertAttendanceSeat($ctx, $this->seatVerifier);

        $companyId = $ctx->activeCompanyId?->value ?? throw new DomainProblem(
            category: ProblemCategory::Authorization,
            errorCode: 'attendance.active_company_required',
            detail: 'Requesting an absence requires an active company.',
        );

        $kind = strtolower(trim($in->kind));
        $t13Code = match ($kind) {
            'vacation' => AbsenceRequest::CODE_VACATION,
            'sick_leave' => AbsenceRequest::CODE_SICK_LEAVE,
            'maternity' => AbsenceRequest::CODE_MATERNITY,
            'unpaid_leave' => 'ДО/16',
            'business_trip' => 'К/06',
            'day_off' => AbsenceRequest::CODE_HOLIDAY_IN_VACATION,
            default => throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'attendance.invalid_absence_kind',
                detail: sprintf('Unsupported absence kind "%s".', $in->kind),
            ),
        };

        $utc = new DateTimeZone('UTC');
        $start = DateTimeImmutable::createFromFormat('!Y-m-d', $in->startsOn, $utc);
        $end = DateTimeImmutable::createFromFormat('!Y-m-d', $in->endsOnExclusive, $utc);
        if ($start === false || $end === false || $start >= $end) {
            throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'attendance.invalid_absence_period',
                detail: 'startsOn must be strictly before endsOnExclusive (YYYY-MM-DD).',
            );
        }

        $saved = $this->absences->save(new AbsenceRequest(
            id: UuidV7::generate(),
            companyId: $companyId,
            employeeMemberId: $ctx->actorUserId->value,
            kind: $kind,
            t13Code: $t13Code,
            startsOn: $start,
            endsOnExclusive: $end,
            status: 'requested',
            reason: $in->reason,
        ));

        if ($this->outboxPublisher !== null) {
            ($this->outboxPublisher)('attendance.absence.requested.v1', $saved->id, [
                'absence_id' => $saved->id,
                'kind' => $saved->kind,
                't13_code' => $saved->t13Code,
            ], $ctx);
        }

        return new RequestAbsenceOutput(
            absenceId: $saved->id,
            kind: $saved->kind,
            t13Code: $saved->t13Code,
            status: $saved->status,
        );
    }
}
