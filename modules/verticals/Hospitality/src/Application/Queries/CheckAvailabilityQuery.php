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
use FlexCrm\Verticals\Hospitality\Domain\Contracts\RatePlanRepository;
use FlexCrm\Verticals\Hospitality\Domain\Contracts\ReservationRepository;
use FlexCrm\Verticals\Hospitality\Domain\Policies\StayQuoteCalculator;
use FlexCrm\Verticals\Hospitality\Domain\ValueObjects\HousekeepingStatus;
use FlexCrm\Verticals\Hospitality\Domain\ValueObjects\StayPeriod;

final readonly class CheckAvailabilityInput
{
    public function __construct(
        #[FromQuery('property_id')]
        public string $propertyId,
        #[FromQuery('check_in_date')]
        public string $checkInDate,
        #[FromQuery('check_out_date')]
        public string $checkOutDate,
        #[FromQuery('room_type_id')]
        public ?string $roomTypeId = null,
        #[FromQuery('rate_plan_id')]
        public ?string $ratePlanId = null,
        #[FromQuery('adults_count')]
        public int $adultsCount = 1,
        #[FromQuery('children_count')]
        public int $childrenCount = 0,
    ) {}
}

final readonly class CheckAvailabilityOutput
{
    /**
     * @param list<array<string, int|string|list<string>|null>> $roomTypes
     */
    public function __construct(
        public string $propertyId,
        public string $checkInDate,
        public string $checkOutDate,
        public int $nights,
        public string $uiResourceUri,
        public array $roomTypes,
    ) {}
}

#[Operation(
    id: 'hospitality.availability.check',
    mutation: false,
    idempotency: IdempotencyPolicy::OPTIONAL,
    transactional: true,
    summary: 'Check available room inventory and nightly quotes for a semi-open stay period [check_in, check_out)',
)]
#[ExposeRest(method: HttpMethod::GET, path: '/api/v1/apps/hospitality/availability')]
#[ExposeMcp(
    name: 'hospitality_check_availability',
    description: 'Check hotel room availability and seasonal quote for [check_in, check_out) with interactive MCP App chessboard UI (ui://hospitality/v1.0.0/chessboard.html).',
    readOnlyHint: true,
    destructiveHint: false,
    idempotentHint: true,
)]
#[RequiresEntitlement(appSlot: 'app:hospitality', requiresUserSeat: true)]
#[RequiresPermission('hospitality.availability.read')]
final readonly class CheckAvailabilityQuery
{
    public const string UI_RESOURCE_URI = 'ui://hospitality/v1.0.0/chessboard.html';

    public function __construct(
        private ReservationRepository $reservations,
        private RatePlanRepository $ratePlans,
        private StayQuoteCalculator $calculator = new StayQuoteCalculator(),
    ) {}

    #[\NoDiscard]
    public function execute(CheckAvailabilityInput $in, OperationContext $ctx): CheckAvailabilityOutput
    {
        $companyId = $ctx->activeCompanyId?->value ?? throw new DomainProblem(
            category: ProblemCategory::Authorization,
            errorCode: 'hospitality.active_company_required',
            detail: 'Checking room availability requires an active company context.',
        );

        $period = StayPeriod::fromDates($in->checkInDate, $in->checkOutDate);
        $roomTypes = $this->ratePlans->listRoomTypesByProperty($companyId, $in->propertyId);
        $rooms = $this->reservations->listRoomsByProperty($companyId, $in->propertyId, $in->roomTypeId);
        $overlapping = $this->reservations->listActiveOverlapping($companyId, $in->propertyId, $period, $in->roomTypeId);

        $occupiedRoomIds = [];
        $unassignedByRoomType = [];
        foreach ($overlapping as $res) {
            if ($res->roomId !== null) {
                $occupiedRoomIds[$res->roomId] = true;
            } else {
                $unassignedByRoomType[$res->roomTypeId] = ($unassignedByRoomType[$res->roomTypeId] ?? 0) + 1;
            }
        }

        $ratePlan = $in->ratePlanId !== null && $in->ratePlanId !== ''
            ? $this->ratePlans->findRatePlan($companyId, $in->ratePlanId)
            : null;

        $resultRoomTypes = [];
        foreach ($roomTypes as $rt) {
            if ($in->roomTypeId !== null && $in->roomTypeId !== '' && $rt->id !== $in->roomTypeId) {
                continue;
            }

            $freeRoomIds = [];
            foreach ($rooms as $room) {
                if (
                    $room->roomTypeId === $rt->id
                    && $room->housekeepingStatus !== HousekeepingStatus::OutOfOrder
                    && ! isset($occupiedRoomIds[$room->id])
                ) {
                    $freeRoomIds[] = $room->id;
                }
            }

            $unassignedPenalty = $unassignedByRoomType[$rt->id] ?? 0;
            $effectiveAvailableCount = max(0, count($freeRoomIds) - $unassignedPenalty);

            $quotedTotalMinor = null;
            $quoteCurrency = null;
            if ($ratePlan !== null) {
                $rates = $this->ratePlans->listSeasonalRatesOverlapping($companyId, $rt->id, $ratePlan->id, $period);
                if ($rates !== []) {
                    $quote = $this->calculator->calculateStayQuote(
                        stayPeriod: $period,
                        roomType: $rt,
                        ratePlan: $ratePlan,
                        seasonalRates: $rates,
                        adultsCount: $in->adultsCount,
                        childrenCount: $in->childrenCount,
                    );
                    $quotedTotalMinor = $quote['total_gross_minor'];
                    $quoteCurrency = $quote['currency'];
                }
            }

            $resultRoomTypes[] = [
                'room_type_id' => $rt->id,
                'room_type_code' => $rt->code,
                'room_type_name' => $rt->name,
                'available_room_count' => $effectiveAvailableCount,
                'available_room_ids' => $freeRoomIds,
                'quoted_total_minor' => $quotedTotalMinor,
                'currency' => $quoteCurrency,
            ];
        }

        return new CheckAvailabilityOutput(
            propertyId: $in->propertyId,
            checkInDate: $period->checkInDate(),
            checkOutDate: $period->checkOutDate(),
            nights: $period->nights(),
            uiResourceUri: self::UI_RESOURCE_URI,
            roomTypes: $resultRoomTypes,
        );
    }
}
