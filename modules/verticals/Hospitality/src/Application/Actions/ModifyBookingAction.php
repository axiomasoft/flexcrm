<?php

declare(strict_types=1);

namespace FlexCrm\Verticals\Hospitality\Application\Actions;

use Closure;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Problem\ProblemCategory;
use FlexCrm\Sdk\Attributes\ExposeMcp;
use FlexCrm\Sdk\Attributes\HitlPolicy;
use FlexCrm\Sdk\Attributes\IdempotencyPolicy;
use FlexCrm\Sdk\Attributes\Operation;
use FlexCrm\Sdk\Attributes\RequiresEntitlement;
use FlexCrm\Sdk\Attributes\RequiresPermission;
use FlexCrm\Sdk\Operations\OperationContext;

final readonly class ModifyBookingInput
{
    public function __construct(
        public string $reservationId,
        public ?string $newCheckInDate = null,
        public ?string $newCheckOutDate = null,
        public ?string $newRoomId = null,
    ) {}
}

final readonly class ModifyBookingOutput
{
    public function __construct(
        public string $reservationId,
        public string $status,
        public string $checkInDate,
        public string $checkOutDate,
    ) {}
}

#[Operation(
    id: 'hospitality.bookings.modify',
    mutation: true,
    idempotency: IdempotencyPolicy::REQUIRED_JCS_24H,
    hitl: HitlPolicy::OPTIONAL_ELICITATION,
    transactional: true,
    summary: 'Modify reservation dates or room assignment while enforcing no-overlap exclusion.',
)]
#[ExposeMcp(
    name: 'hospitality_modify_booking',
    description: 'Update reservation stay dates or room assignment while checking room availability.',
    idempotentHint: true,
)]
#[RequiresEntitlement(appSlot: 'app:hospitality', requiresUserSeat: true)]
#[RequiresPermission('hospitality.bookings.write', resourceParam: 'reservationId', entityType: 'hospitality.reservation')]
final readonly class ModifyBookingAction
{
    /**
     * @param ?Closure(string, string, ?string, ?string, ?string): array{status: string, check_in: string, check_out: string} $bookingModifier
     */
    public function __construct(
        private ?Closure $bookingModifier = null,
    ) {}

    #[\NoDiscard]
    public function execute(ModifyBookingInput $in, OperationContext $ctx): ModifyBookingOutput
    {
        $companyId = $ctx->activeCompanyId?->value ?? throw new DomainProblem(
            category: ProblemCategory::Authorization,
            errorCode: 'hospitality.active_company_required',
            detail: 'Modifying a booking requires an active company context.',
        );

        if ($this->bookingModifier === null) {
            throw new DomainProblem(
                category: ProblemCategory::Internal,
                errorCode: 'hospitality.booking_modifier_unbound',
                detail: 'Booking modifier handler is not bound.',
            );
        }

        $res = ($this->bookingModifier)($companyId, $in->reservationId, $in->newCheckInDate, $in->newCheckOutDate, $in->newRoomId);

        return new ModifyBookingOutput(
            reservationId: $in->reservationId,
            status: $res['status'],
            checkInDate: $res['check_in'],
            checkOutDate: $res['check_out'],
        );
    }
}
