<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Calendar\Application\Queries;

use DateTimeImmutable;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Problem\ProblemCategory;
use FlexCrm\Modules\Calendar\Domain\Contracts\EventRepository;
use FlexCrm\Modules\Calendar\Domain\Problems\CalendarProblems;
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

final readonly class ListCalendarEventsInput
{
    public function __construct(
        #[FromQuery('fromIso8601')]
        public string $fromIso8601,
        #[FromQuery('untilIso8601')]
        public string $untilIso8601,
        #[FromQuery('calendarId')]
        public ?string $calendarId = null,
    ) {}
}

final readonly class CalendarEventItem
{
    public function __construct(
        public string $eventId,
        public string $calendarId,
        public string $icalUid,
        public string $title,
        public string $startsAtIso8601,
        public string $endsAtIso8601,
        public string $timezone,
        public string $status,
        public string $transparency,
        public ?string $rrule,
        public ?string $subjectRef,
        public int $version,
    ) {}
}

final readonly class ListCalendarEventsOutput
{
    /**
     * @param list<CalendarEventItem> $items
     */
    public function __construct(
        public array $items,
    ) {}
}

#[Operation(
    id: 'calendar.events.list',
    mutation: false,
    idempotency: IdempotencyPolicy::NONE,
    hitl: HitlPolicy::NONE,
    summary: 'List calendar events within a UTC time range',
)]
#[ExposeRest(method: HttpMethod::GET, path: '/api/v1/calendar/events')]
#[ExposeWire(path: '/internal/v1/calendar/events/list', allowedCallers: ['crm', 'ai'], mutation: false)]
#[ExposeMcp(
    name: 'calendar_list_events',
    description: 'List calendar events within the specified UTC interval.',
    readOnlyHint: true,
    destructiveHint: false,
    idempotentHint: true,
)]
#[RequiresEntitlement(appSlot: 'plan:base', featureKey: 'calendar.core.enabled')]
#[RequiresPermission('calendar.event.view')]
final readonly class ListCalendarEventsQuery
{
    public function __construct(
        private EventRepository $events,
    ) {}

    #[\NoDiscard]
    public function execute(ListCalendarEventsInput $in, OperationContext $ctx): ListCalendarEventsOutput
    {
        $companyId = $ctx->activeCompanyId?->value ?? throw new DomainProblem(
            category: ProblemCategory::Authorization,
            errorCode: 'calendar.active_company_required',
            detail: 'Listing events requires an active company.',
        );

        try {
            $fromUtc = new DateTimeImmutable($in->fromIso8601);
            $untilUtc = new DateTimeImmutable($in->untilIso8601);
        } catch (\Throwable) {
            throw CalendarProblems::invalid('Invalid ISO-8601 range for ListCalendarEventsQuery.');
        }

        if ($fromUtc >= $untilUtc) {
            throw CalendarProblems::invalid('fromIso8601 must be strictly before untilIso8601.');
        }

        $rows = $this->events->listByRange($companyId, $in->calendarId, $fromUtc, $untilUtc);
        $items = [];
        foreach ($rows as $ev) {
            $items[] = new CalendarEventItem(
                eventId: $ev->id,
                calendarId: $ev->calendarId,
                icalUid: $ev->icalUid,
                title: $ev->title,
                startsAtIso8601: $ev->startsAtUtc->format(\DateTimeInterface::ATOM),
                endsAtIso8601: $ev->endsAtUtc->format(\DateTimeInterface::ATOM),
                timezone: $ev->timezone,
                status: $ev->status,
                transparency: $ev->transparency,
                rrule: $ev->rrule,
                subjectRef: $ev->subjectRef,
                version: $ev->version,
            );
        }

        return new ListCalendarEventsOutput($items);
    }
}
