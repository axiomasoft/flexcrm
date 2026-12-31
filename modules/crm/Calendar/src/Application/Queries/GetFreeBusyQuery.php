<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Calendar\Application\Queries;

use DateTimeImmutable;
use FlexCMS\Kernel\Problem\DomainProblem;
use FlexCMS\Kernel\Problem\ProblemCategory;
use FlexCrm\Modules\Calendar\Domain\Contracts\EventRepository;
use FlexCrm\Modules\Calendar\Domain\Problems\CalendarProblems;
use FlexCMS\Sdk\Attributes\ExposeMcp;
use FlexCMS\Sdk\Attributes\ExposeRest;
use FlexCMS\Sdk\Attributes\ExposeWire;
use FlexCMS\Sdk\Attributes\HitlPolicy;
use FlexCMS\Sdk\Attributes\HttpMethod;
use FlexCMS\Sdk\Attributes\IdempotencyPolicy;
use FlexCMS\Sdk\Attributes\Operation;
use FlexCMS\Sdk\Attributes\RequiresEntitlement;
use FlexCMS\Sdk\Attributes\RequiresPermission;
use FlexCMS\Sdk\Operations\OperationContext;

final readonly class GetFreeBusyInput
{
    /**
     * @param list<string> $calendarIds
     */
    public function __construct(
        public array $calendarIds,
        public string $fromIso8601,
        public string $untilIso8601,
    ) {}
}

final readonly class FreeBusyIntervalItem
{
    public function __construct(
        public string $calendarId,
        public string $startsAtIso8601,
        public string $endsAtIso8601,
    ) {}
}

final readonly class GetFreeBusyOutput
{
    /**
     * @param list<FreeBusyIntervalItem> $busyIntervals
     */
    public function __construct(
        public array $busyIntervals,
    ) {}
}

#[Operation(
    id: 'calendar.availability.get_free_busy',
    mutation: false,
    idempotency: IdempotencyPolicy::NONE,
    hitl: HitlPolicy::NONE,
    summary: 'Compute merged Free/Busy intervals across target calendars without leaking private titles',
)]
#[ExposeRest(method: HttpMethod::POST, path: '/api/v1/calendar/free-busy')]
#[ExposeWire(path: '/internal/v1/calendar/availability/get-free-busy', allowedCallers: ['crm', 'ai'], mutation: false)]
#[ExposeMcp(
    name: 'calendar_get_free_busy',
    description: 'Return opaque busy intervals for one or more calendars without exposing event details.',
    readOnlyHint: true,
    destructiveHint: false,
    idempotentHint: true,
)]
#[RequiresEntitlement(appSlot: 'plan:base', featureKey: 'calendar.core.enabled')]
#[RequiresPermission('calendar.event.view_busy')]
final readonly class GetFreeBusyQuery
{
    public function __construct(
        private EventRepository $events,
    ) {}

    #[\NoDiscard]
    public function execute(GetFreeBusyInput $in, OperationContext $ctx): GetFreeBusyOutput
    {
        $companyId = $ctx->activeScopeId?->value ?? throw new DomainProblem(
            category: ProblemCategory::Authorization,
            errorCode: 'calendar.active_company_required',
            detail: 'Free/Busy lookup requires an active company.',
        );

        try {
            $fromUtc = new DateTimeImmutable($in->fromIso8601);
            $untilUtc = new DateTimeImmutable($in->untilIso8601);
        } catch (\Throwable) {
            throw CalendarProblems::invalid('Invalid ISO-8601 range for GetFreeBusyQuery.');
        }

        if ($fromUtc >= $untilUtc) {
            throw CalendarProblems::invalid('fromIso8601 must be strictly before untilIso8601.');
        }

        $events = $this->events->listBusyForCalendars($companyId, $in->calendarIds, $fromUtc, $untilUtc);
        $intervals = [];
        foreach ($events as $ev) {
            if ($ev->status === 'cancelled' || $ev->transparency === 'transparent') {
                continue;
            }
            $clampedStart = max($fromUtc, $ev->startsAtUtc);
            $clampedEnd = min($untilUtc, $ev->endsAtUtc);
            if ($clampedStart < $clampedEnd) {
                $intervals[] = new FreeBusyIntervalItem(
                    calendarId: $ev->calendarId,
                    startsAtIso8601: $clampedStart->format(\DateTimeInterface::ATOM),
                    endsAtIso8601: $clampedEnd->format(\DateTimeInterface::ATOM),
                );
            }
        }

        return new GetFreeBusyOutput($intervals);
    }
}
