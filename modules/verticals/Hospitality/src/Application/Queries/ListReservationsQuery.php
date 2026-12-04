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
use FlexCrm\Verticals\Hospitality\Domain\ValueObjects\StayPeriod;

final readonly class ListReservationsInput
{
    public function __construct(
        public string $propertyId,
        public string $fromDate,
        public string $toDate,
        public ?string $roomTypeId = null,
    ) {}
}

final readonly class ReservationSummaryItem
{
    public function __construct(
        public string $reservationId,
        public string $bookingCode,
        public string $status,
        public string $checkInDate,
        public string $checkOutDate,
        public ?string $roomId,
    ) {}
}

final readonly class ListReservationsOutput
{
    /**
     * @param list<ReservationSummaryItem> $reservations
     */
    public function __construct(
        public array $reservations,
        public int $totalCount,
    ) {}
}

#[Operation(
    id: 'hospitality.bookings.list',
    mutation: false,
    idempotency: IdempotencyPolicy::NONE,
    hitl: HitlPolicy::NONE,
    transactional: true,
    summary: 'List active hotel reservations overlapping the requested stay window.',
)]
#[ExposeMcp(
    name: 'hospitality_list_reservations',
    description: 'List reservations overlapping a date range for a hospitality property.',
    readOnlyHint: true,
)]
#[RequiresEntitlement(appSlot: 'app:hospitality', requiresUserSeat: true)]
#[RequiresPermission('hospitality.bookings.read')]
final readonly class ListReservationsQuery
{
    public function __construct(
        private ?ReservationRepository $reservations = null,
    ) {}

    #[\NoDiscard]
    public function execute(ListReservationsInput $in, OperationContext $ctx): ListReservationsOutput
    {
        $companyId = $ctx->activeCompanyId?->value ?? throw new DomainProblem(
            category: ProblemCategory::Authorization,
            errorCode: 'hospitality.active_company_required',
            detail: 'Listing reservations requires an active company context.',
        );

        if ($this->reservations === null) {
            throw new DomainProblem(
                category: ProblemCategory::Internal,
                errorCode: 'hospitality.reservation_repository_unbound',
                detail: 'ReservationRepository is not bound.',
            );
        }

        $period = StayPeriod::fromDates($in->fromDate, $in->toDate);
        $rows = $this->reservations->listActiveOverlapping($companyId, $in->propertyId, $period, $in->roomTypeId);
        $items = [];
        foreach ($rows as $row) {
            $items[] = new ReservationSummaryItem(
                reservationId: $row->id,
                bookingCode: $row->bookingCode,
                status: $row->status->value,
                checkInDate: $row->period->checkIn->format('Y-m-d'),
                checkOutDate: $row->period->checkOut->format('Y-m-d'),
                roomId: $row->assignedRoomId,
            );
        }

        return new ListReservationsOutput(
            reservations: $items,
            totalCount: count($items),
        );
    }
}
