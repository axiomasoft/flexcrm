<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Calendar\Application\Queries;

use DateTimeImmutable;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Problem\ProblemCategory;
use FlexCrm\Modules\Calendar\Domain\Contracts\ResourceBookingRepository;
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

final readonly class ListBookingSlotsInput
{
    public function __construct(
        #[FromQuery('resourceId')]
        public string $resourceId,
        #[FromQuery('fromIso8601')]
        public string $fromIso8601,
        #[FromQuery('untilIso8601')]
        public string $untilIso8601,
    ) {}
}

final readonly class BookingSlotItem
{
    public function __construct(
        public string $bookingId,
        public string $resourceId,
        public string $eventId,
        public string $startsAtIso8601,
        public string $endsAtIso8601,
        public string $status,
    ) {}
}

final readonly class ListBookingSlotsOutput
{
    /**
     * @param list<BookingSlotItem> $items
     */
    public function __construct(
        public array $items,
    ) {}
}

#[Operation(
    id: 'calendar.bookings.list_slots',
    mutation: false,
    idempotency: IdempotencyPolicy::NONE,
    hitl: HitlPolicy::NONE,
    summary: 'List confirmed and active booking slots for a resource',
)]
#[ExposeRest(method: HttpMethod::GET, path: '/api/v1/calendar/bookings/slots')]
#[ExposeWire(path: '/internal/v1/calendar/bookings/list-slots', allowedCallers: ['crm', 'ai'], mutation: false)]
#[ExposeMcp(
    name: 'calendar_list_booking_slots',
    description: 'List active booking slots for a specific meeting room or resource.',
    readOnlyHint: true,
    destructiveHint: false,
    idempotentHint: true,
)]
#[RequiresEntitlement(appSlot: 'plan:base', featureKey: 'calendar.core.enabled')]
#[RequiresPermission('calendar.booking.view')]
final readonly class ListBookingSlotsQuery
{
    public function __construct(
        private ResourceBookingRepository $bookings,
    ) {}

    #[\NoDiscard]
    public function execute(ListBookingSlotsInput $in, OperationContext $ctx): ListBookingSlotsOutput
    {
        $companyId = $ctx->activeCompanyId?->value ?? throw new DomainProblem(
            category: ProblemCategory::Authorization,
            errorCode: 'calendar.active_company_required',
            detail: 'Listing booking slots requires an active company.',
        );

        try {
            $fromUtc = new DateTimeImmutable($in->fromIso8601);
            $untilUtc = new DateTimeImmutable($in->untilIso8601);
        } catch (\Throwable) {
            throw CalendarProblems::invalid('Invalid ISO-8601 range for ListBookingSlotsQuery.');
        }

        if ($fromUtc >= $untilUtc) {
            throw CalendarProblems::invalid('fromIso8601 must be strictly before untilIso8601.');
        }

        $rows = $this->bookings->listBookingsInRange($companyId, $in->resourceId, $fromUtc, $untilUtc);
        $items = [];
        foreach ($rows as $b) {
            $items[] = new BookingSlotItem(
                bookingId: $b->id,
                resourceId: $b->resourceId,
                eventId: $b->eventId,
                startsAtIso8601: $b->slot->startsAtUtc->format(\DateTimeInterface::ATOM),
                endsAtIso8601: $b->slot->endsAtUtc->format(\DateTimeInterface::ATOM),
                status: $b->status,
            );
        }

        return new ListBookingSlotsOutput($items);
    }
}
