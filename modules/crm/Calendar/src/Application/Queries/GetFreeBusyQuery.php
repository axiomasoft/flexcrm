<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Calendar\Application\Queries;

use DateTimeImmutable;
use Flex\Kernel\Problem\DomainProblem;
use Flex\Kernel\Problem\ProblemCategory;
use FlexCrm\Modules\Calendar\Domain\Contracts\EventRepository;
use FlexCrm\Modules\Calendar\Domain\Problems\CalendarProblems;
use Flex\Sdk\Attributes\ExposeMcp;
use Flex\Sdk\Attributes\ExposeRest;
use Flex\Sdk\Attributes\ExposeWire;
use Flex\Sdk\Attributes\HitlPolicy;
use Flex\Sdk\Attributes\HttpMethod;
use Flex\Sdk\Attributes\IdempotencyPolicy;
use Flex\Sdk\Attributes\Operation;
use Flex\Sdk\Attributes\RequiresEntitlement;
use Flex\Sdk\Attributes\RequiresPermission;
use Flex\Sdk\Operations\OperationContext;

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
