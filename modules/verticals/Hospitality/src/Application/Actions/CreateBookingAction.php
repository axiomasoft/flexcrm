<?php

declare(strict_types=1);

namespace FlexCrm\Verticals\Hospitality\Application\Actions;

use Closure;
use DateTimeImmutable;
use DateTimeZone;
use FlexChassis\Kernel\Identifiers\UuidV7;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Problem\ProblemCategory;
use FlexCrm\Sdk\Attributes\ExposeMcp;
use FlexCrm\Sdk\Attributes\ExposeRest;
use FlexCrm\Sdk\Attributes\HitlPolicy;
use FlexCrm\Sdk\Attributes\HttpMethod;
use FlexCrm\Sdk\Attributes\IdempotencyPolicy;
use FlexCrm\Sdk\Attributes\Operation;
use FlexCrm\Sdk\Attributes\RequiresEntitlement;
use FlexCrm\Sdk\Attributes\RequiresPermission;
use FlexCrm\Sdk\Operations\OperationContext;
use FlexCrm\Verticals\Hospitality\Domain\Contracts\FolioRepository;
use FlexCrm\Verticals\Hospitality\Domain\Contracts\RatePlanRepository;
use FlexCrm\Verticals\Hospitality\Domain\Contracts\ReservationRepository;
use FlexCrm\Verticals\Hospitality\Domain\Entities\Folio;
use FlexCrm\Verticals\Hospitality\Domain\Entities\FolioCharge;
use FlexCrm\Verticals\Hospitality\Domain\Entities\Reservation;
use FlexCrm\Verticals\Hospitality\Domain\Policies\StayQuoteCalculator;
use FlexCrm\Verticals\Hospitality\Domain\ValueObjects\ReservationStatus;
use FlexCrm\Verticals\Hospitality\Domain\ValueObjects\StayPeriod;

final readonly class CreateBookingInput
{
    public function __construct(
        public string $propertyId,
        public string $roomTypeId,
        public string $ratePlanId,
        public string $checkInDate,
        public string $checkOutDate,
        public string $guestContactId,
        public int $adultsCount = 1,
        public int $childrenCount = 0,
        public ?string $roomId = null,
        public ?string $payerCompanyId = null,
        public ?string $bookingCode = null,
        public string $status = 'confirmed',
        public ?string $otaChannelCode = 'direct',
        public ?string $otaExternalId = null,
    ) {}
}

final readonly class CreateBookingOutput
{
    public function __construct(
        public string $reservationId,
        public string $folioId,
        public string $bookingCode,
        public string $status,
        public ?string $roomId,
        public string $checkInDate,
        public string $checkOutDate,
        public int $quotedTotalMinor,
        public string $currency,
    ) {}
}

#[Operation(
    id: 'hospitality.bookings.create',
    mutation: true,
    idempotency: IdempotencyPolicy::REQUIRED_JCS_24H,
    hitl: HitlPolicy::REQUIRED_CONFIRMATION_GATE,
    transactional: true,
    summary: 'Create a hotel reservation and open guest folio with PG 19 GiST anti-overbooking enforcement',
)]
#[ExposeRest(method: HttpMethod::POST, path: '/api/v1/apps/hospitality/bookings', successStatus: 201)]
#[ExposeMcp(
    name: 'hospitality_create_booking',
    description: 'Create a hotel booking with PG GiST overlap protection (requires ConfirmationGate at1: ticket).',
    readOnlyHint: false,
    destructiveHint: false,
    idempotentHint: false,
)]
#[RequiresEntitlement(appSlot: 'app:hospitality', requiresUserSeat: true)]
#[RequiresPermission('hospitality.bookings.write')]
final readonly class CreateBookingAction
{
    /**
     * @param ?Closure(): DateTimeImmutable $clock
     */
    public function __construct(
        private ReservationRepository $reservations,
        private RatePlanRepository $ratePlans,
        private FolioRepository $folios,
        private StayQuoteCalculator $calculator = new StayQuoteCalculator(),
        private ?Closure $clock = null,
    ) {}

    #[\NoDiscard]
    public function execute(CreateBookingInput $in, OperationContext $ctx): CreateBookingOutput
    {
        if ($ctx->channel === 'mcp' && ($ctx->idempotencyKey === null || ! str_starts_with($ctx->idempotencyKey, 'at1:'))) {
            throw new DomainProblem(
                category: ProblemCategory::PreconditionFailed,
                errorCode: 'hospitality.confirmation_required',
                detail: 'Creating a booking via MCP requires a valid ConfirmationGate ticket (at1:).',
                httpStatusOverride: 428,
            );
        }

        $companyId = $ctx->activeCompanyId?->value ?? throw new DomainProblem(
            category: ProblemCategory::Authorization,
            errorCode: 'hospitality.active_company_required',
            detail: 'Creating a booking requires an active company context.',
        );

        $period = StayPeriod::fromDates($in->checkInDate, $in->checkOutDate);
        $status = ReservationStatus::tryFrom($in->status) ?? throw new DomainProblem(
            category: ProblemCategory::Validation,
            errorCode: 'hospitality.invalid_reservation_state',
            detail: sprintf('Unsupported initial reservation status "%s".', $in->status),
        );

        if (! in_array($status, [ReservationStatus::Hold, ReservationStatus::Confirmed], true)) {
            throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'hospitality.invalid_reservation_state',
                detail: 'New bookings must start in "hold" or "confirmed" status.',
            );
        }

        $roomType = $this->ratePlans->findRoomType($companyId, $in->roomTypeId)
            ?? throw new DomainProblem(
                category: ProblemCategory::NotFound,
                errorCode: 'hospitality.room_type_not_found',
                detail: sprintf('Room type "%s" was not found.', $in->roomTypeId),
            );

        $ratePlan = $this->ratePlans->findRatePlan($companyId, $in->ratePlanId)
            ?? throw new DomainProblem(
                category: ProblemCategory::NotFound,
                errorCode: 'hospitality.rate_plan_not_found',
                detail: sprintf('Rate plan "%s" was not found.', $in->ratePlanId),
            );

        if ($in->roomId !== null && $in->roomId !== '') {
            $room = $this->reservations->findRoom($companyId, $in->roomId, forUpdate: true)
                ?? throw new DomainProblem(
                    category: ProblemCategory::NotFound,
                    errorCode: 'hospitality.room_not_found',
                    detail: sprintf('Room "%s" was not found.', $in->roomId),
                );
            if ($room->propertyId !== $in->propertyId || $room->roomTypeId !== $in->roomTypeId) {
                throw new DomainProblem(
                    category: ProblemCategory::Validation,
                    errorCode: 'hospitality.room_type_mismatch',
                    detail: 'Selected room does not belong to the requested property and room type.',
                );
            }
        }

        $rates = $this->ratePlans->listSeasonalRatesOverlapping($companyId, $roomType->id, $ratePlan->id, $period);
        $quote = $this->calculator->calculateStayQuote(
            stayPeriod: $period,
            roomType: $roomType,
            ratePlan: $ratePlan,
            seasonalRates: $rates,
            adultsCount: $in->adultsCount,
            childrenCount: $in->childrenCount,
        );

        $now = $this->nowUtc();
        $reservationId = UuidV7::generate();
        $bookingCode = $in->bookingCode !== null && trim($in->bookingCode) !== ''
            ? trim($in->bookingCode)
            : 'RES-'.strtoupper(substr(str_replace('-', '', $reservationId), -8));

        $reservation = new Reservation(
            id: $reservationId,
            accountId: $ctx->accountId->value,
            companyId: $companyId,
            propertyId: $in->propertyId,
            roomTypeId: $roomType->id,
            roomId: $in->roomId !== '' ? $in->roomId : null,
            ratePlanId: $ratePlan->id,
            bookingCode: $bookingCode,
            stayPeriod: $period,
            status: $status,
            guestContactId: $in->guestContactId,
            payerCompanyId: $in->payerCompanyId !== '' ? $in->payerCompanyId : null,
            adultsCount: $in->adultsCount,
            childrenCount: $in->childrenCount,
            quotedTotalMinor: $quote['total_gross_minor'],
            currency: $quote['currency'],
            otaChannelCode: $in->otaChannelCode,
            otaExternalId: $in->otaExternalId,
            createdBy: $ctx->actorUserId->value,
            createdAt: $now,
            updatedAt: $now,
        );

        $savedReservation = $this->reservations->save($reservation);

        $folioId = UuidV7::generate();
        $folio = new Folio(
            id: $folioId,
            accountId: $ctx->accountId->value,
            companyId: $companyId,
            reservationId: $savedReservation->id,
            folioNumber: 'FOL-'.$bookingCode,
            status: 'open',
            totalNetMinor: $quote['accommodation_net_minor'],
            totalVatMinor: $quote['accommodation_vat_minor'],
            totalGrossMinor: $quote['accommodation_gross_minor'],
            paidMinor: 0,
            currency: $quote['currency'],
            financeOperationId: null,
            closedAt: null,
            createdAt: $now,
        );
        $this->folios->saveFolio($folio);

        foreach ($quote['nightly_breakdown'] as $nightLine) {
            $this->folios->appendCharge(new FolioCharge(
                id: UuidV7::generate(),
                accountId: $ctx->accountId->value,
                companyId: $companyId,
                folioId: $folio->id,
                chargeDate: $nightLine['night_date'],
                serviceCode: $nightLine['service_code'],
                description: $nightLine['description'],
                quantityFixed6: $nightLine['quantity_fixed6'],
                unitPriceNetMinor: $nightLine['unit_price_net_minor'],
                netMinor: $nightLine['net_minor'],
                vatRateCode: $nightLine['vat_rate_code'],
                vatMinor: $nightLine['vat_minor'],
                grossMinor: $nightLine['gross_minor'],
                createdBy: $ctx->actorUserId->value,
                createdAt: $now,
            ));
        }

        return new CreateBookingOutput(
            reservationId: $savedReservation->id,
            folioId: $folio->id,
            bookingCode: $savedReservation->bookingCode,
            status: $savedReservation->status->value,
            roomId: $savedReservation->roomId,
            checkInDate: $period->checkInDate(),
            checkOutDate: $period->checkOutDate(),
            quotedTotalMinor: $savedReservation->quotedTotalMinor,
            currency: $savedReservation->currency,
        );
    }

    private function nowUtc(): DateTimeImmutable
    {
        if ($this->clock !== null) {
            return ($this->clock)();
        }

        return new DateTimeImmutable('now', new DateTimeZone('UTC'));
    }
}
