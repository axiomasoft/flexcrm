<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Calendar\Application\Actions;

use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Problem\ProblemCategory;
use FlexCrm\Modules\Calendar\Domain\Contracts\ResourceBookingRepository;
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

final readonly class ReleaseResourceBookingInput
{
    public function __construct(
        #[FromRoute('bookingId')]
        public string $bookingId,
    ) {}
}

final readonly class ReleaseResourceBookingOutput
{
    public function __construct(
        public string $bookingId,
        public string $resourceId,
        public string $status,
    ) {}
}

#[Operation(
    id: 'calendar.resources.release_booking',
    mutation: true,
    idempotency: IdempotencyPolicy::REQUIRED_JCS_24H,
    hitl: HitlPolicy::REQUIRED_CONFIRMATION_GATE,
    summary: 'Release an existing confirmed resource booking under HITL confirmation gate',
)]
#[ExposeRest(method: HttpMethod::POST, path: '/api/v1/calendar/bookings/{bookingId}/release')]
#[ExposeWire(path: '/internal/v1/calendar/resources/release-booking', allowedCallers: ['crm', 'ai'], mutation: true)]
#[ExposeMcp(
    name: 'calendar_release_resource_booking',
    description: 'Release a confirmed resource booking (requires at1: ConfirmationGate ticket).',
    readOnlyHint: false,
    destructiveHint: false,
    idempotentHint: true,
)]
#[RequiresEntitlement(appSlot: 'plan:base', featureKey: 'calendar.resource_booking.enabled')]
#[RequiresPermission('calendar.resource.manage', resourceParam: 'bookingId')]
final readonly class ReleaseResourceBookingAction
{
    public function __construct(
        private ResourceBookingRepository $bookings,
        private ?CalendarOutboxPublisher $outbox = null,
    ) {}

    #[\NoDiscard]
    public function execute(ReleaseResourceBookingInput $in, OperationContext $ctx): ReleaseResourceBookingOutput
    {
        if ($ctx->idempotencyKey === null || ! str_starts_with($ctx->idempotencyKey, 'at1:')) {
            throw new DomainProblem(
                category: ProblemCategory::PreconditionFailed,
                errorCode: 'calendar.confirmation_required',
                detail: 'Releasing a resource booking requires a ConfirmationGate ticket (at1:).',
                httpStatusOverride: 428,
            );
        }

        $companyId = $ctx->activeCompanyId?->value ?? throw new DomainProblem(
            category: ProblemCategory::Authorization,
            errorCode: 'calendar.active_company_required',
            detail: 'Releasing a booking requires an active company.',
        );

        $released = $this->bookings->release($companyId, strtolower(trim($in->bookingId)));

        $this->outbox?->publish('calendar.resource.released.v1', $released->id, [
            'booking_id' => $released->id,
            'resource_id' => $released->resourceId,
        ], $ctx);

        return new ReleaseResourceBookingOutput(
            bookingId: $released->id,
            resourceId: $released->resourceId,
            status: $released->status,
        );
    }
}
