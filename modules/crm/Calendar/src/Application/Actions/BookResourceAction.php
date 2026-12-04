<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Calendar\Application\Actions;

use FlexChassis\Kernel\Identifiers\UuidV7;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Problem\ProblemCategory;
use FlexCrm\Modules\Calendar\Domain\Contracts\ResourceBookingRepository;
use FlexCrm\Modules\Calendar\Domain\Entities\ResourceBooking;
use FlexCrm\Modules\Calendar\Domain\ValueObjects\TimeSlotRange;
use FlexCrm\Modules\Calendar\Infrastructure\Outbox\CalendarOutboxPublisher;
use FlexCrm\Sdk\Attributes\ExposeMcp;
use FlexCrm\Sdk\Attributes\ExposeRest;
use FlexCrm\Sdk\Attributes\ExposeWire;
use FlexCrm\Sdk\Attributes\FromRoute;
use FlexCrm\Sdk\Attributes\HitlPolicy;
use FlexCrm\Sdk\Attributes\HttpMethod;
use FlexCrm\Sdk\Attributes\IdempotencyPolicy;
use FlexCrm\Sdk\Attributes\Operation;
use FlexCrm\Sdk\Attributes\RequiresEntitlement;
use FlexCrm\Sdk\Attributes\RequiresPermission;
use FlexCrm\Sdk\Operations\OperationContext;

final readonly class BookResourceInput
{
    public function __construct(
        #[FromRoute('resourceId')]
        public string $resourceId,
        public string $eventId,
        public string $startsAtIso8601,
        public string $endsAtIso8601,
    ) {}
}

final readonly class BookResourceOutput
{
    public function __construct(
        public string $bookingId,
        public string $resourceId,
        public string $eventId,
        public string $slotTstzRange,
        public string $status,
    ) {}
}

#[Operation(
    id: 'calendar.resources.book',
    mutation: true,
    idempotency: IdempotencyPolicy::REQUIRED_JCS_24H,
    hitl: HitlPolicy::OPTIONAL_ELICITATION,
    summary: 'Book a meeting room or equipment resource protected by PostgreSQL 19 GiST EXCLUDE',
)]
#[ExposeRest(method: HttpMethod::POST, path: '/api/v1/calendar/resources/{resourceId}/book', successStatus: 201)]
#[ExposeWire(path: '/internal/v1/calendar/resources/book', allowedCallers: ['crm', 'ai'], mutation: true)]
#[ExposeMcp(
    name: 'calendar_book_resource',
    description: 'Reserve a meeting room or resource for a UTC tstzrange slot; rejects overlaps with 409 calendar.slot_conflict.',
    readOnlyHint: false,
    destructiveHint: false,
    idempotentHint: true,
)]
#[RequiresEntitlement(appSlot: 'plan:base', featureKey: 'calendar.resource_booking.enabled')]
#[RequiresPermission('calendar.resource.book', resourceParam: 'resourceId')]
final readonly class BookResourceAction
{
    public function __construct(
        private ResourceBookingRepository $bookings,
        private ?CalendarOutboxPublisher $outbox = null,
    ) {}

    #[\NoDiscard]
    public function execute(BookResourceInput $in, OperationContext $ctx): BookResourceOutput
    {
        $companyId = $ctx->activeCompanyId?->value ?? throw new DomainProblem(
            category: ProblemCategory::Authorization,
            errorCode: 'calendar.active_company_required',
            detail: 'Booking a resource requires an active company.',
        );

        $slot = TimeSlotRange::fromIso8601($in->startsAtIso8601, $in->endsAtIso8601);

        $booking = new ResourceBooking(
            id: UuidV7::generate(),
            companyId: $companyId,
            resourceId: strtolower(trim($in->resourceId)),
            eventId: strtolower(trim($in->eventId)),
            bookedByUserId: $ctx->actorUserId->value,
            slot: $slot,
            status: 'confirmed',
        );

        $saved = $this->bookings->createConfirmed($booking);

        $this->outbox?->publish('calendar.resource.booked.v1', $saved->id, [
            'booking_id' => $saved->id,
            'resource_id' => $saved->resourceId,
            'event_id' => $saved->eventId,
            'slot' => $saved->slot->toPgTstzRange(),
        ], $ctx);

        return new BookResourceOutput(
            bookingId: $saved->id,
            resourceId: $saved->resourceId,
            eventId: $saved->eventId,
            slotTstzRange: $saved->slot->toPgTstzRange(),
            status: $saved->status,
        );
    }
}
