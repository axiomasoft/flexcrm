<?php

declare(strict_types=1);

namespace FlexCrm\Verticals\Hospitality\Application\Actions;

use Closure;
use DateTimeImmutable;
use DateTimeZone;
use FlexCMS\Kernel\Problem\DomainProblem;
use FlexCMS\Kernel\Problem\ProblemCategory;
use FlexCMS\Sdk\Attributes\ExposeRest;
use FlexCMS\Sdk\Attributes\FromRoute;
use FlexCMS\Sdk\Attributes\HttpMethod;
use FlexCMS\Sdk\Attributes\IdempotencyPolicy;
use FlexCMS\Sdk\Attributes\Operation;
use FlexCMS\Sdk\Attributes\RequiresEntitlement;
use FlexCMS\Sdk\Attributes\RequiresPermission;
use FlexCMS\Sdk\Operations\OperationContext;
use FlexCrm\Verticals\Hospitality\Domain\Contracts\ReservationRepository;

final readonly class AssignRoomInput
{
    public function __construct(
        #[FromRoute('reservationId')]
        public string $reservationId,
        public string $roomId,
    ) {}
}

final readonly class AssignRoomOutput
{
    public function __construct(
        public string $reservationId,
        public string $roomId,
        public string $status,
    ) {}
}

#[Operation(
    id: 'hospitality.bookings.assign_room',
    mutation: true,
    idempotency: IdempotencyPolicy::REQUIRED_JCS_24H,
    transactional: true,
    summary: 'Assign a physical room to a reservation with PG GiST overlap protection (23P01 -> 409)',
)]
#[ExposeRest(method: HttpMethod::POST, path: '/api/v1/apps/hospitality/bookings/{reservationId}/assign-room')]
#[RequiresEntitlement(appSlot: 'app:hospitality', requiresUserSeat: true)]
#[RequiresPermission('hospitality.bookings.write', resourceParam: 'reservationId', entityType: 'hospitality.reservation')]
final readonly class AssignRoomAction
{
    /**
     * @param ?Closure(): DateTimeImmutable $clock
     */
    public function __construct(
        private ReservationRepository $reservations,
        private ?Closure $clock = null,
    ) {}

    #[\NoDiscard]
    public function execute(AssignRoomInput $in, OperationContext $ctx): AssignRoomOutput
    {
        $companyId = $ctx->activeScopeId?->value ?? throw new DomainProblem(
            category: ProblemCategory::Authorization,
            errorCode: 'hospitality.active_company_required',
            detail: 'Assigning a room requires an active company context.',
        );

        $now = $this->clock !== null ? ($this->clock)() : new DateTimeImmutable('now', new DateTimeZone('UTC'));
        $updated = $this->reservations->assignRoom($companyId, $in->reservationId, $in->roomId, $now);

        return new AssignRoomOutput(
            reservationId: $updated->id,
            roomId: (string) $updated->roomId,
            status: $updated->status->value,
        );
    }
}
