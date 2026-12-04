<?php

declare(strict_types=1);

namespace FlexCrm\Verticals\Hospitality\Application\Queries;

use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Problem\ProblemCategory;
use FlexCrm\Sdk\Attributes\ExposeMcp;
use FlexCrm\Sdk\Attributes\ExposeRest;
use FlexCrm\Sdk\Attributes\FromQuery;
use FlexCrm\Sdk\Attributes\HttpMethod;
use FlexCrm\Sdk\Attributes\IdempotencyPolicy;
use FlexCrm\Sdk\Attributes\Operation;
use FlexCrm\Sdk\Attributes\RequiresEntitlement;
use FlexCrm\Sdk\Attributes\RequiresPermission;
use FlexCrm\Sdk\Operations\OperationContext;
use FlexCrm\Verticals\Hospitality\Domain\Contracts\ReservationRepository;
use FlexCrm\Verticals\Hospitality\Domain\ValueObjects\StayPeriod;

final readonly class GetChessboardGridInput
{
    public function __construct(
        #[FromQuery('property_id')]
        public string $propertyId,
        #[FromQuery('from_date')]
        public string $fromDate,
        #[FromQuery('to_date')]
        public string $toDate,
        #[FromQuery('room_type_id')]
        public ?string $roomTypeId = null,
    ) {}
}

final readonly class GetChessboardGridOutput
{
    /**
     * @param list<array<string, string|null>> $rooms
     * @param list<array<string, string|null>> $bookings
     */
    public function __construct(
        public string $propertyId,
        public string $fromDate,
        public string $toDate,
        public string $uiResourceUri,
        public array $rooms,
        public array $bookings,
    ) {}
}

#[Operation(
    id: 'hospitality.chessboard.grid',
    mutation: false,
    idempotency: IdempotencyPolicy::OPTIONAL,
    transactional: true,
    summary: 'Return room inventory rows and overlapping reservation blocks for the PMS chessboard grid',
)]
#[ExposeRest(method: HttpMethod::GET, path: '/api/v1/apps/hospitality/chessboard')]
#[ExposeMcp(
    name: 'hospitality_get_room_board',
    description: 'Return room inventory rows and overlapping reservation blocks for the PMS chessboard grid.',
    readOnlyHint: true,
    idempotentHint: true,
)]
#[RequiresEntitlement(appSlot: 'app:hospitality', requiresUserSeat: true)]
#[RequiresPermission('hospitality.availability.read')]
final readonly class GetChessboardGridQuery
{
    public function __construct(
        private ReservationRepository $reservations,
    ) {}

    #[\NoDiscard]
    public function execute(GetChessboardGridInput $in, OperationContext $ctx): GetChessboardGridOutput
    {
        $companyId = $ctx->activeCompanyId?->value ?? throw new DomainProblem(
            category: ProblemCategory::Authorization,
            errorCode: 'hospitality.active_company_required',
            detail: 'Reading the chessboard grid requires an active company context.',
        );

        $period = StayPeriod::fromDates($in->fromDate, $in->toDate);
        $rooms = $this->reservations->listRoomsByProperty($companyId, $in->propertyId, $in->roomTypeId);
        $activeBookings = $this->reservations->listActiveOverlapping($companyId, $in->propertyId, $period, $in->roomTypeId);

        $roomRows = [];
        foreach ($rooms as $room) {
            $roomRows[] = [
                'room_id' => $room->id,
                'room_type_id' => $room->roomTypeId,
                'room_number' => $room->roomNumber,
                'floor_label' => $room->floorLabel,
                'housekeeping_status' => $room->housekeepingStatus->value,
            ];
        }

        $bookingRows = [];
        foreach ($activeBookings as $booking) {
            $bookingRows[] = [
                'reservation_id' => $booking->id,
                'booking_code' => $booking->bookingCode,
                'room_id' => $booking->roomId,
                'room_type_id' => $booking->roomTypeId,
                'check_in_date' => $booking->stayPeriod->checkInDate(),
                'check_out_date' => $booking->stayPeriod->checkOutDate(),
                'status' => $booking->status->value,
            ];
        }

        return new GetChessboardGridOutput(
            propertyId: $in->propertyId,
            fromDate: $period->checkInDate(),
            toDate: $period->checkOutDate(),
            uiResourceUri: CheckAvailabilityQuery::UI_RESOURCE_URI,
            rooms: $roomRows,
            bookings: $bookingRows,
        );
    }
}
