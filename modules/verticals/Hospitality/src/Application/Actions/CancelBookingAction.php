<?php

declare(strict_types=1);

namespace FlexCrm\Verticals\Hospitality\Application\Actions;

use Closure;
use Flex\Kernel\Problem\DomainProblem;
use Flex\Kernel\Problem\ProblemCategory;
use Flex\Sdk\Attributes\ExposeMcp;
use Flex\Sdk\Attributes\HitlPolicy;
use Flex\Sdk\Attributes\IdempotencyPolicy;
use Flex\Sdk\Attributes\Operation;
use Flex\Sdk\Attributes\RequiresEntitlement;
use Flex\Sdk\Attributes\RequiresPermission;
use Flex\Sdk\Operations\OperationContext;

final readonly class CancelBookingInput
{
    public function __construct(
        public string $reservationId,
        public string $reason,
    ) {}
}

final readonly class CancelBookingOutput
{
    public function __construct(
        public string $reservationId,
        public string $status,
        public bool $releasedRoomHold,
    ) {}
}

#[Operation(
    id: 'hospitality.bookings.cancel',
    mutation: true,
    idempotency: IdempotencyPolicy::REQUIRED_JCS_24H,
    hitl: HitlPolicy::REQUIRED_CONFIRMATION_GATE,
    transactional: true,
    summary: 'Cancel an active hospitality reservation after HITL confirmation and release room inventory.',
)]
#[ExposeMcp(
    name: 'hospitality_cancel_booking',
    description: 'Cancel a reservation and release its room occupancy hold (requires confirmation).',
    destructiveHint: true,
    idempotentHint: true,
)]
#[RequiresEntitlement(appSlot: 'app:hospitality', requiresUserSeat: true)]
#[RequiresPermission('hospitality.bookings.write', resourceParam: 'reservationId', entityType: 'hospitality.reservation')]
final readonly class CancelBookingAction
{
    /**
     * @param ?Closure(string, string, string): bool $bookingCanceller
     */
    public function __construct(
        private ?Closure $bookingCanceller = null,
    ) {}

    #[\NoDiscard]
    public function execute(CancelBookingInput $in, OperationContext $ctx): CancelBookingOutput
    {
        $companyId = $ctx->activeScopeId?->value ?? throw new DomainProblem(
            category: ProblemCategory::Authorization,
            errorCode: 'hospitality.active_company_required',
            detail: 'Cancelling a booking requires an active company context.',
        );

        if ($this->bookingCanceller === null) {
            throw new DomainProblem(
                category: ProblemCategory::Internal,
                errorCode: 'hospitality.booking_canceller_unbound',
                detail: 'Booking canceller handler is not bound.',
            );
        }

        $released = ($this->bookingCanceller)($companyId, $in->reservationId, $in->reason);

        return new CancelBookingOutput(
            reservationId: $in->reservationId,
            status: 'cancelled',
            releasedRoomHold: $released,
        );
    }
}
