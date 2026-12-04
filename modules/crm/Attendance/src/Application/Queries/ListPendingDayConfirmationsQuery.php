<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Attendance\Application\Queries;

use Closure;
use DateTimeImmutable;
use DateTimeZone;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Problem\ProblemCategory;
use FlexCrm\Modules\Attendance\Application\Services\TkRfHolidayRuleService;
use FlexCrm\Modules\Attendance\Domain\Contracts\DayOverrideRepository;
use FlexCrm\Sdk\Attributes\ExposeMcp;
use FlexCrm\Sdk\Attributes\ExposeRest;
use FlexCrm\Sdk\Attributes\ExposeWire;
use FlexCrm\Sdk\Attributes\FromQuery;
use FlexCrm\Sdk\Attributes\HitlPolicy;
use FlexCrm\Sdk\Attributes\HttpMethod;
use FlexCrm\Sdk\Attributes\IdempotencyPolicy;
use FlexCrm\Sdk\Attributes\Operation;
use FlexCrm\Sdk\Attributes\RequiresEntitlement;
use FlexCrm\Sdk\Attributes\RequiresPermission;
use FlexCrm\Sdk\Operations\OperationContext;

final readonly class ListPendingDayConfirmationsInput
{
    public function __construct(
        #[FromQuery('employeeId')]
        public ?string $employeeId = null,
        #[FromQuery('fromDate')]
        public ?string $fromDate = null,
        #[FromQuery('toDate')]
        public ?string $toDate = null,
    ) {}
}

final readonly class PendingDayConfirmationItem
{
    public function __construct(
        public string $overrideId,
        public string $employeeId,
        public string $workDate,
        public string $t13Code,
        public int $workedMinutes,
    ) {}
}

final readonly class ListPendingDayConfirmationsOutput
{
    /**
     * @param list<PendingDayConfirmationItem> $items
     */
    public function __construct(
        public array $items,
    ) {}
}

#[Operation(
    id: 'attendance.confirmations.list_pending',
    mutation: false,
    idempotency: IdempotencyPolicy::NONE,
    hitl: HitlPolicy::NONE,
    summary: 'List work day sessions and overrides pending manager confirmation',
)]
#[ExposeRest(method: HttpMethod::GET, path: '/api/v1/attendance/day-sessions/pending')]
#[ExposeWire(path: '/internal/v1/attendance/confirmations/list-pending', allowedCallers: ['crm', 'ai'], mutation: false)]
#[ExposeMcp(
    name: 'attendance_list_pending_confirmations',
    description: 'List pending employee work day confirmations.',
    readOnlyHint: true,
    destructiveHint: false,
    idempotentHint: true,
)]
#[RequiresEntitlement(appSlot: 'app:attendance', featureKey: 'attendance.core.enabled', requiresUserSeat: true)]
#[RequiresPermission('attendance.day_session.confirm')]
final readonly class ListPendingDayConfirmationsQuery
{
    /**
     * @param (Closure(OperationContext): bool)|null $seatVerifier
     */
    public function __construct(
        private DayOverrideRepository $overrides,
        private ?Closure $seatVerifier = null,
    ) {}

    #[\NoDiscard]
    public function execute(
        ListPendingDayConfirmationsInput $in,
        OperationContext $ctx,
    ): ListPendingDayConfirmationsOutput {
        TkRfHolidayRuleService::assertAttendanceSeat($ctx, $this->seatVerifier);

        $companyId = $ctx->activeCompanyId?->value ?? throw new DomainProblem(
            category: ProblemCategory::Authorization,
            errorCode: 'attendance.active_company_required',
            detail: 'Listing pending confirmations requires an active company.',
        );

        $utc = new DateTimeZone('UTC');
        $from = $in->fromDate !== null ? new DateTimeImmutable($in->fromDate, $utc) : new DateTimeImmutable('first day of this month', $utc);
        $to = $in->toDate !== null ? new DateTimeImmutable($in->toDate, $utc) : new DateTimeImmutable('last day of this month', $utc);
        $employeeId = $in->employeeId ?? $ctx->actorUserId->value;

        $rows = $this->overrides->listForEmployeeInRange($companyId, $employeeId, $from, $to);
        $items = [];
        foreach ($rows as $row) {
            if ($row->t13Code === 'НН/30' || str_starts_with($row->t13Code, 'PENDING')) {
                $items[] = new PendingDayConfirmationItem(
                    overrideId: $row->id,
                    employeeId: $row->employeeMemberId,
                    workDate: $row->workDate->format('Y-m-d'),
                    t13Code: $row->t13Code,
                    workedMinutes: $row->workedMinutes->minutes,
                );
            }
        }

        return new ListPendingDayConfirmationsOutput($items);
    }
}
