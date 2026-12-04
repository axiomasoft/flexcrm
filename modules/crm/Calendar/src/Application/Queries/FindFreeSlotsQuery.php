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
use FlexCrm\Sdk\Attributes\HitlPolicy;
use FlexCrm\Sdk\Attributes\HttpMethod;
use FlexCrm\Sdk\Attributes\IdempotencyPolicy;
use FlexCrm\Sdk\Attributes\Operation;
use FlexCrm\Sdk\Attributes\RequiresEntitlement;
use FlexCrm\Sdk\Attributes\RequiresPermission;
use FlexCrm\Sdk\Operations\OperationContext;

final readonly class FindFreeSlotsInput
{
    /**
     * @param list<string> $calendarIds
     */
    public function __construct(
        public array $calendarIds,
        public string $fromIso8601,
        public string $untilIso8601,
        public int $durationMinutes = 30,
        public int $limit = 20,
    ) {}
}

final readonly class FreeSlotItem
{
    public function __construct(
        public string $startsAtIso8601,
        public string $endsAtIso8601,
        public int $durationMinutes,
    ) {}
}

final readonly class FindFreeSlotsOutput
{
    /**
     * @param list<FreeSlotItem> $slots
     */
    public function __construct(
        public array $slots,
    ) {}
}

#[Operation(
    id: 'calendar.availability.find_free_slots',
    mutation: false,
    idempotency: IdempotencyPolicy::NONE,
    hitl: HitlPolicy::NONE,
    summary: 'Find common free time slots across target calendars',
)]
#[ExposeRest(method: HttpMethod::POST, path: '/api/v1/calendar/free-slots')]
#[ExposeWire(path: '/internal/v1/calendar/availability/find-free-slots', allowedCallers: ['crm', 'ai'], mutation: false)]
#[ExposeMcp(
    name: 'calendar_find_free_slots',
    description: 'Find available meeting slots of a given integer minute duration across calendars.',
    readOnlyHint: true,
    destructiveHint: false,
    idempotentHint: true,
)]
#[RequiresEntitlement(appSlot: 'plan:base', featureKey: 'calendar.core.enabled')]
#[RequiresPermission('calendar.event.view_busy')]
final readonly class FindFreeSlotsQuery
{
    public function __construct(
        private EventRepository $events,
    ) {}

    #[\NoDiscard]
    public function execute(FindFreeSlotsInput $in, OperationContext $ctx): FindFreeSlotsOutput
    {
        $companyId = $ctx->activeCompanyId?->value ?? throw new DomainProblem(
            category: ProblemCategory::Authorization,
            errorCode: 'calendar.active_company_required',
            detail: 'Finding free slots requires an active company.',
        );

        if ($in->durationMinutes < 5 || $in->durationMinutes > 1440) {
            throw CalendarProblems::invalid('durationMinutes must be between 5 and 1440.');
        }

        try {
            $fromUtc = new DateTimeImmutable($in->fromIso8601);
            $untilUtc = new DateTimeImmutable($in->untilIso8601);
        } catch (\Throwable) {
            throw CalendarProblems::invalid('Invalid ISO-8601 range for FindFreeSlotsQuery.');
        }

        if ($fromUtc >= $untilUtc) {
            throw CalendarProblems::invalid('fromIso8601 must be strictly before untilIso8601.');
        }

        $busyEvents = $this->events->listBusyForCalendars($companyId, $in->calendarIds, $fromUtc, $untilUtc);
        $intervals = [];
        foreach ($busyEvents as $ev) {
            if ($ev->status === 'cancelled' || $ev->transparency === 'transparent') {
                continue;
            }
            $intervals[] = [$ev->startsAtUtc->getTimestamp(), $ev->endsAtUtc->getTimestamp()];
        }
        usort($intervals, static fn (array $a, array $b): int => $a[0] <=> $b[0]);

        $merged = [];
        foreach ($intervals as [$s, $e]) {
            if ($merged === [] || $s > $merged[count($merged) - 1][1]) {
                $merged[] = [$s, $e];
            } else {
                $merged[count($merged) - 1][1] = max($merged[count($merged) - 1][1], $e);
            }
        }

        $durationSec = $in->durationMinutes * 60;
        $maxSlots = max(1, min(100, $in->limit));
        $cursor = $fromUtc->getTimestamp();
        $endTs = $untilUtc->getTimestamp();
        $slots = [];

        foreach ($merged as [$bs, $be]) {
            if ($bs > $cursor && ($bs - $cursor) >= $durationSec) {
                $slots[] = new FreeSlotItem(
                    startsAtIso8601: gmdate(\DateTimeInterface::ATOM, $cursor),
                    endsAtIso8601: gmdate(\DateTimeInterface::ATOM, $bs),
                    durationMinutes: intdiv($bs - $cursor, 60),
                );
                if (count($slots) >= $maxSlots) {
                    return new FindFreeSlotsOutput($slots);
                }
            }
            $cursor = max($cursor, $be);
        }

        if ($endTs > $cursor && ($endTs - $cursor) >= $durationSec && count($slots) < $maxSlots) {
            $slots[] = new FreeSlotItem(
                startsAtIso8601: gmdate(\DateTimeInterface::ATOM, $cursor),
                endsAtIso8601: gmdate(\DateTimeInterface::ATOM, $endTs),
                durationMinutes: intdiv($endTs - $cursor, 60),
            );
        }

        return new FindFreeSlotsOutput($slots);
    }
}
