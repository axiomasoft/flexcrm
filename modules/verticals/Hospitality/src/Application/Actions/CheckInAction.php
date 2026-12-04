<?php

declare(strict_types=1);

namespace FlexCrm\Verticals\Hospitality\Application\Actions;

use Closure;
use DateTimeImmutable;
use DateTimeZone;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Problem\ProblemCategory;
use FlexCrm\Sdk\Attributes\ExposeMcp;
use FlexCrm\Sdk\Attributes\ExposeRest;
use FlexCrm\Sdk\Attributes\FromRoute;
use FlexCrm\Sdk\Attributes\HttpMethod;
use FlexCrm\Sdk\Attributes\IdempotencyPolicy;
use FlexCrm\Sdk\Attributes\Operation;
use FlexCrm\Sdk\Attributes\RequiresEntitlement;
use FlexCrm\Sdk\Attributes\RequiresPermission;
use FlexCrm\Sdk\Operations\OperationContext;
use FlexCrm\Verticals\Hospitality\Domain\Contracts\ReservationRepository;
use FlexCrm\Verticals\Hospitality\Domain\ValueObjects\ReservationStatus;

final readonly class CheckInInput
{
    public function __construct(
        #[FromRoute('reservationId')]
        public string $reservationId,
        public ?string $roomId = null,
    ) {}
}

final readonly class CheckInOutput
{
    public function __construct(
        public string $reservationId,
        public string $roomId,
        public string $status,
    ) {}
}

#[Operation(
    id: 'hospitality.bookings.check_in',
    mutation: true,
    idempotency: IdempotencyPolicy::REQUIRED_JCS_24H,
    transactional: true,
    summary: 'Check in a reservation after ensuring room assignment and housekeeping readiness',
)]
#[ExposeRest(method: HttpMethod::POST, path: '/api/v1/apps/hospitality/bookings/{reservationId}/check-in')]
#[ExposeMcp(
    name: 'hospitality_checkin_guest',
    description: 'Check in a reservation after verifying room assignment and housekeeping readiness.',
    idempotentHint: true,
)]
#[RequiresEntitlement(appSlot: 'app:hospitality', requiresUserSeat: true)]
#[RequiresPermission('hospitality.bookings.write', resourceParam: 'reservationId', entityType: 'hospitality.reservation')]
final readonly class CheckInAction
{
    /**
     * @param ?Closure(): DateTimeImmutable $clock
     */
    public function __construct(
        private ReservationRepository $reservations,
        private ?Closure $clock = null,
    ) {}

    #[\NoDiscard]
    public function execute(CheckInInput $in, OperationContext $ctx): CheckInOutput
    {
        $companyId = $ctx->activeCompanyId?->value ?? throw new DomainProblem(
            category: ProblemCategory::Authorization,
            errorCode: 'hospitality.active_company_required',
            detail: 'Checking in a guest requires an active company context.',
        );

        $now = $this->clock !== null ? ($this->clock)() : new DateTimeImmutable('now', new DateTimeZone('UTC'));
        $reservation = $this->reservations->findById($companyId, $in->reservationId, forUpdate: true)
            ?? throw new DomainProblem(
                category: ProblemCategory::NotFound,
                errorCode: 'hospitality.reservation_not_found',
                detail: sprintf('Reservation "%s" was not found.', $in->reservationId),
            );

        if (! $reservation->status->canCheckIn()) {
            throw new DomainProblem(
                category: ProblemCategory::Conflict,
                errorCode: 'hospitality.invalid_reservation_state',
                detail: sprintf('Cannot check in reservation from status "%s".', $reservation->status->value),
                httpStatusOverride: 409,
            );
        }

        if ($in->roomId !== null && $in->roomId !== '') {
            $reservation = $this->reservations->assignRoom($companyId, $reservation->id, $in->roomId, $now);
        }

        if ($reservation->roomId === null) {
            throw new DomainProblem(
                category: ProblemCategory::PreconditionFailed,
                errorCode: 'hospitality.room_assignment_required',
                detail: 'A physical room must be assigned before check-in.',
            );
        }

        $room = $this->reservations->findRoom($companyId, $reservation->roomId, forUpdate: true)
            ?? throw new DomainProblem(
                category: ProblemCategory::NotFound,
                errorCode: 'hospitality.room_not_found',
                detail: sprintf('Room "%s" was not found.', $reservation->roomId),
            );

        if (! $room->housekeepingStatus->isReadyForCheckIn()) {
            throw new DomainProblem(
                category: ProblemCategory::Conflict,
                errorCode: 'hospitality.room_not_ready',
                detail: sprintf(
                    'Room "%s" housekeeping status "%s" is not ready for check-in.',
                    $room->roomNumber,
                    $room->housekeepingStatus->value,
                ),
                httpStatusOverride: 409,
            );
        }

        $checkedIn = $this->reservations->save($reservation->withStatus(ReservationStatus::CheckedIn, $now));

        return new CheckInOutput(
            reservationId: $checkedIn->id,
            roomId: (string) $checkedIn->roomId,
            status: $checkedIn->status->value,
        );
    }
}
