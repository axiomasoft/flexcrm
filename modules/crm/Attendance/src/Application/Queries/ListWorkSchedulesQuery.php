<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Attendance\Application\Queries;

use Closure;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Problem\ProblemCategory;
use FlexCrm\Modules\Attendance\Application\Services\TkRfHolidayRuleService;
use FlexCrm\Modules\Attendance\Domain\Contracts\WorkScheduleRepository;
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

final readonly class ListWorkSchedulesInput
{
    public function __construct() {}
}

final readonly class WorkScheduleItem
{
    public function __construct(
        public string $scheduleId,
        public string $workCalendarId,
        public string $title,
        public int $weeklyMinutes,
        public int $dailyDefaultMinutes,
    ) {}
}

final readonly class ListWorkSchedulesOutput
{
    /**
     * @param list<WorkScheduleItem> $items
     */
    public function __construct(
        public array $items,
    ) {}
}

#[Operation(
    id: 'attendance.schedules.list',
    mutation: false,
    idempotency: IdempotencyPolicy::NONE,
    hitl: HitlPolicy::NONE,
    summary: 'List configured employee work schedules in the active company',
)]
#[ExposeRest(method: HttpMethod::GET, path: '/api/v1/attendance/work-schedules')]
#[ExposeWire(path: '/internal/v1/attendance/schedules/list', allowedCallers: ['crm', 'ai'], mutation: false)]
#[ExposeMcp(
    name: 'attendance_list_work_schedules',
    description: 'List configured work schedules (weekly_minutes in integer minutes).',
    readOnlyHint: true,
    destructiveHint: false,
    idempotentHint: true,
)]
#[RequiresEntitlement(appSlot: 'app:attendance', featureKey: 'attendance.core.enabled', requiresUserSeat: true)]
#[RequiresPermission('attendance.schedule.view')]
final readonly class ListWorkSchedulesQuery
{
    /**
     * @param (Closure(OperationContext): bool)|null $seatVerifier
     */
    public function __construct(
        private WorkScheduleRepository $schedules,
        private ?Closure $seatVerifier = null,
    ) {}

    #[\NoDiscard]
    public function execute(ListWorkSchedulesInput $in, OperationContext $ctx): ListWorkSchedulesOutput
    {
        TkRfHolidayRuleService::assertAttendanceSeat($ctx, $this->seatVerifier);

        $companyId = $ctx->activeCompanyId?->value ?? throw new DomainProblem(
            category: ProblemCategory::Authorization,
            errorCode: 'attendance.active_company_required',
            detail: 'Listing work schedules requires an active company.',
        );

        $rows = $this->schedules->listByCompany($companyId);
        $items = [];
        foreach ($rows as $s) {
            $items[] = new WorkScheduleItem(
                scheduleId: $s->id,
                workCalendarId: $s->workCalendarId,
                title: $s->title,
                weeklyMinutes: $s->weeklyMinutes->minutes,
                dailyDefaultMinutes: $s->dailyDefaultMinutes,
            );
        }

        return new ListWorkSchedulesOutput($items);
    }
}
