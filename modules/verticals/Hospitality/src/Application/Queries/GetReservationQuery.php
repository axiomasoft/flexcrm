<?php

declare(strict_types=1);

namespace FlexCrm\Verticals\Hospitality\Application\Queries;

use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Problem\ProblemCategory;
use FlexCrm\Sdk\Attributes\ExposeMcp;
use FlexCrm\Sdk\Attributes\HitlPolicy;
use FlexCrm\Sdk\Attributes\IdempotencyPolicy;
use FlexCrm\Sdk\Attributes\Operation;
use FlexCrm\Sdk\Attributes\RequiresEntitlement;
use FlexCrm\Sdk\Attributes\RequiresPermission;
use FlexCrm\Sdk\Operations\OperationContext;
use FlexCrm\Verticals\Hospitality\Domain\Contracts\ReservationRepository;

final readonly class GetReservationInput
{
    public function __construct(
        public string $reservationId,
    ) {}
}

final readonly class GetReservationOutput
{
    public function __construct(
        public string $reservationId,
        public string $bookingCode,
        public string $propertyId,
        public string $roomTypeId,
        public ?string $assignedRoomId,
        public string $status,
        public string $checkInDate,
        public string $checkOutDate,
    ) {}
}

#[Operation(
    id: 'hospitality.bookings.get',
    mutation: false,
    idempotency: IdempotencyPolicy::NONE,
    hitl: HitlPolicy::NONE,
    transactional: true,
    summary: 'Read a single hospitality reservation by identifier with room assignment and status.',
)]
#[ExposeMcp(
    name: 'hospitality_get_reservation',
    description: 'Read reservation details, stay dates, assigned room, and booking status.',
    readOnlyHint: true,
)]
#[RequiresEntitlement(appSlot: 'app:hospitality', requiresUserSeat: true)]
#[RequiresPermission('hospitality.bookings.read', resourceParam: 'reservationId', entityType: 'hospitality.reservation')]
final readonly class GetReservationQuery
{
    public function __construct(
        private ?ReservationRepository $reservations = null,
    ) {}

    #[\NoDiscard]
    public function execute(GetReservationInput $in, OperationContext $ctx): GetReservationOutput
    {
        $companyId = $ctx->activeCompanyId?->value ?? throw new DomainProblem(
            category: ProblemCategory::Authorization,
            errorCode: 'hospitality.active_company_required',
            detail: 'Reading a reservation requires an active company context.',
        );

        if ($this->reservations === null) {
            throw new DomainProblem(
                category: ProblemCategory::Internal,
                errorCode: 'hospitality.reservation_repository_unbound',
                detail: 'ReservationRepository is not bound.',
            );
        }

        $reservation = $this->reservations->findById($companyId, $in->reservationId);
        if ($reservation === null) {
            throw new DomainProblem(
                category: ProblemCategory::NotFound,
                errorCode: 'hospitality.reservation_not_found',
                detail: sprintf('Reservation "%s" was not found.', $in->reservationId),
                httpStatusOverride: 404,
            );
        }

        return new GetReservationOutput(
            reservationId: $reservation->id,
            bookingCode: $reservation->bookingCode,
            propertyId: $reservation->propertyId,
            roomTypeId: $reservation->roomTypeId,
            assignedRoomId: $reservation->assignedRoomId,
            status: $reservation->status->value,
            checkInDate: $reservation->period->checkIn->format('Y-m-d'),
            checkOutDate: $reservation->period->checkOut->format('Y-m-d'),
        );
    }
}
