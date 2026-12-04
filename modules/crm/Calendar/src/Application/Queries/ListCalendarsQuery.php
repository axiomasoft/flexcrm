<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Calendar\Application\Queries;

use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Problem\ProblemCategory;
use FlexCrm\Modules\Calendar\Domain\Contracts\CalendarRepository;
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

final readonly class ListCalendarsInput
{
    public function __construct(
        #[FromQuery('kind')]
        public ?string $kind = null,
    ) {}
}

final readonly class CalendarSummaryItem
{
    public function __construct(
        public string $calendarId,
        public string $kind,
        public string $name,
        public ?string $ownerUserId,
        public string $caldavUri,
        public int $syncTokenSeq,
        public int $ctag,
        public bool $isDefault,
    ) {}
}

final readonly class ListCalendarsOutput
{
    /**
     * @param list<CalendarSummaryItem> $items
     */
    public function __construct(
        public array $items,
    ) {}
}

#[Operation(
    id: 'calendar.calendars.list',
    mutation: false,
    idempotency: IdempotencyPolicy::NONE,
    hitl: HitlPolicy::NONE,
    summary: 'List visible personal, shared, company, and resource calendars',
)]
#[ExposeRest(method: HttpMethod::GET, path: '/api/v1/calendar/calendars')]
#[ExposeWire(path: '/internal/v1/calendar/calendars/list', allowedCallers: ['crm', 'ai'], mutation: false)]
#[ExposeMcp(
    name: 'calendar_list_calendars',
    description: 'List calendars visible to the current actor in the active company.',
    readOnlyHint: true,
    destructiveHint: false,
    idempotentHint: true,
)]
#[RequiresEntitlement(appSlot: 'plan:base', featureKey: 'calendar.core.enabled')]
#[RequiresPermission('calendar.calendar.view')]
final readonly class ListCalendarsQuery
{
    public function __construct(
        private CalendarRepository $calendars,
    ) {}

    #[\NoDiscard]
    public function execute(ListCalendarsInput $in, OperationContext $ctx): ListCalendarsOutput
    {
        $companyId = $ctx->activeCompanyId?->value ?? throw new DomainProblem(
            category: ProblemCategory::Authorization,
            errorCode: 'calendar.active_company_required',
            detail: 'Listing calendars requires an active company.',
        );

        $rows = $this->calendars->listVisibleForActor($companyId, $ctx->actorUserId->value, $in->kind);

        $items = [];
        foreach ($rows as $cal) {
            $items[] = new CalendarSummaryItem(
                calendarId: $cal->id,
                kind: $cal->kind,
                name: $cal->name,
                ownerUserId: $cal->ownerUserId,
                caldavUri: $cal->caldavUri,
                syncTokenSeq: $cal->syncTokenSeq,
                ctag: $cal->ctag,
                isDefault: $cal->isDefault,
            );
        }

        return new ListCalendarsOutput($items);
    }
}
