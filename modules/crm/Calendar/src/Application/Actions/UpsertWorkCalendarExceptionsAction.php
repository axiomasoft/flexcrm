<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Calendar\Application\Actions;

use DateTimeImmutable;
use DateTimeZone;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Problem\ProblemCategory;
use FlexCrm\Modules\Calendar\Domain\Contracts\WorkCalendarRepository;
use FlexCrm\Modules\Calendar\Domain\Entities\WorkCalendarException;
use FlexCrm\Modules\Calendar\Domain\Problems\CalendarProblems;
use FlexCrm\Sdk\Attributes\ExposeRest;
use FlexCrm\Sdk\Attributes\HitlPolicy;
use FlexCrm\Sdk\Attributes\HttpMethod;
use FlexCrm\Sdk\Attributes\IdempotencyPolicy;
use FlexCrm\Sdk\Attributes\Operation;
use FlexCrm\Sdk\Attributes\RequiresEntitlement;
use FlexCrm\Sdk\Attributes\RequiresPermission;
use FlexCrm\Sdk\Operations\OperationContext;

final readonly class WorkCalendarExceptionItemInput
{
    public function __construct(
        public string $exceptionOn,
        public string $dayKind,
        public int $workMinutes,
    ) {}
}

final readonly class UpsertWorkCalendarExceptionsInput
{
    /**
     * @param list<WorkCalendarExceptionItemInput> $exceptions
     */
    public function __construct(
        public string $calendarCode,
        public array $exceptions,
    ) {}
}

final readonly class UpsertWorkCalendarExceptionsOutput
{
    public function __construct(
        public string $calendarCode,
        public int $upsertedCount,
    ) {}
}

/**
 * Administrative action for maintaining regional holidays and calendar exceptions
 * on `Calendar`-owned `calendar.work_calendar_exceptions` (not exposed as an MCP tool).
 */
#[Operation(
    id: 'calendar.work_calendars.upsert_exceptions',
    mutation: true,
    idempotency: IdempotencyPolicy::REQUIRED_JCS_24H,
    hitl: HitlPolicy::NONE,
    summary: 'Upsert production calendar exceptions in Calendar-owned work_calendar_exceptions',
)]
#[ExposeRest(method: HttpMethod::POST, path: '/api/v1/calendar/work-calendars/exceptions')]
#[RequiresEntitlement(appSlot: 'plan:base', featureKey: 'calendar.core.enabled')]
#[RequiresPermission('calendar.work_calendar.manage')]
final readonly class UpsertWorkCalendarExceptionsAction
{
    private const array ALLOWED_KINDS = [
        'holiday',
        'weekend_transfer_workday',
        'shortened_preholiday',
        'regional_holiday',
    ];

    public function __construct(
        private WorkCalendarRepository $workCalendars,
    ) {}

    #[\NoDiscard]
    public function execute(
        UpsertWorkCalendarExceptionsInput $in,
        OperationContext $ctx,
    ): UpsertWorkCalendarExceptionsOutput {
        $companyId = $ctx->activeCompanyId?->value ?? throw new DomainProblem(
            category: ProblemCategory::Authorization,
            errorCode: 'calendar.active_company_required',
            detail: 'Updating work calendar exceptions requires an active company.',
        );

        $calendar = $this->workCalendars->findByCode($companyId, $in->calendarCode)
            ?? throw CalendarProblems::fromCode('work_calendar_not_found', 404, 'Work calendar not found.');

        $utc = new DateTimeZone('UTC');
        $entities = [];
        foreach ($in->exceptions as $item) {
            if (! in_array($item->dayKind, self::ALLOWED_KINDS, true)) {
                throw CalendarProblems::invalid(sprintf('Unsupported dayKind "%s".', $item->dayKind));
            }
            if ($item->workMinutes < 0 || $item->workMinutes > 1440) {
                throw CalendarProblems::invalid('workMinutes must be between 0 and 1440.');
            }
            $date = DateTimeImmutable::createFromFormat('!Y-m-d', $item->exceptionOn, $utc);
            if ($date === false) {
                throw CalendarProblems::invalid('exceptionOn must be YYYY-MM-DD.');
            }
            $entities[] = new WorkCalendarException(
                calendarId: $calendar->id,
                companyId: $companyId,
                exceptionOn: $date,
                dayKind: $item->dayKind,
                workMinutes: $item->workMinutes,
            );
        }

        $count = $this->workCalendars->upsertExceptions($companyId, $calendar->calendarCode, $entities);

        return new UpsertWorkCalendarExceptionsOutput(
            calendarCode: $calendar->calendarCode,
            upsertedCount: $count,
        );
    }
}
