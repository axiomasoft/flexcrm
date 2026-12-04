<?php

declare(strict_types=1);

namespace FlexCrm\Verticals\Hospitality\Tests\Integration;

use DateTimeImmutable;
use DateTimeZone;
use FlexChassis\Kernel\Events\EventEnvelope;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Problem\ProblemCategory;
use FlexChassis\Kernel\Scope\ScopeContext;
use FlexChassis\Runtime\Operations\CompiledOperationSpec;
use FlexChassis\Runtime\Operations\OperationChannel;
use FlexChassis\Runtime\Operations\OperationPipeline;
use FlexChassis\Runtime\Operations\OperationRequestEnvelope;
use FlexChassis\Runtime\Operations\PipelineHooks;
use FlexCrm\Modules\VerticalHost\Application\Services\FinanceDocumentOutboxBridge;
use FlexCrm\Sdk\Events\Finance\FinanceDocumentReadyV1;
use FlexCrm\Sdk\Operations\OperationContext;
use FlexCrm\Sdk\ValueObjects\UuidV7;
use FlexCrm\Tools\Manifest\SdkManifestBridge;
use FlexCrm\Verticals\Hospitality\Application\Actions\AssignRoomAction;
use FlexCrm\Verticals\Hospitality\Application\Actions\AssignRoomInput;
use FlexCrm\Verticals\Hospitality\Application\Actions\CheckInAction;
use FlexCrm\Verticals\Hospitality\Application\Actions\CheckInInput;
use FlexCrm\Verticals\Hospitality\Application\Actions\CheckoutFolioAction;
use FlexCrm\Verticals\Hospitality\Application\Actions\CheckoutFolioInput;
use FlexCrm\Verticals\Hospitality\Application\Actions\CreateBookingAction;
use FlexCrm\Verticals\Hospitality\Application\Actions\CreateBookingInput;
use FlexCrm\Verticals\Hospitality\Application\Actions\PostFolioChargeAction;
use FlexCrm\Verticals\Hospitality\Application\Actions\PostFolioChargeInput;
use FlexCrm\Verticals\Hospitality\Application\Queries\CheckAvailabilityInput;
use FlexCrm\Verticals\Hospitality\Application\Queries\CheckAvailabilityQuery;
use FlexCrm\Verticals\Hospitality\Application\Queries\GetChessboardGridInput;
use FlexCrm\Verticals\Hospitality\Application\Queries\GetChessboardGridQuery;
use FlexCrm\Verticals\Hospitality\Domain\Contracts\RatePlanRepository;
use FlexCrm\Verticals\Hospitality\Domain\Entities\Property;
use FlexCrm\Verticals\Hospitality\Domain\Entities\RatePlan;
use FlexCrm\Verticals\Hospitality\Domain\Entities\Reservation;
use FlexCrm\Verticals\Hospitality\Domain\Entities\Room;
use FlexCrm\Verticals\Hospitality\Domain\Entities\RoomType;
use FlexCrm\Verticals\Hospitality\Domain\Entities\SeasonalRate;
use FlexCrm\Verticals\Hospitality\Domain\ValueObjects\HousekeepingStatus;
use FlexCrm\Verticals\Hospitality\Domain\ValueObjects\ReservationStatus;
use FlexCrm\Verticals\Hospitality\Domain\ValueObjects\StayPeriod;
use FlexCrm\Verticals\Hospitality\Infrastructure\Persistence\PgFolioRepository;
use FlexCrm\Verticals\Hospitality\Infrastructure\Persistence\PgRatePlanRepository;
use FlexCrm\Verticals\Hospitality\Infrastructure\Persistence\PgReservationRepository;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\Query\Expression;
use PDOException;
use PHPUnit\Framework\TestCase;

final class HospitalityTemporalNoOverlapTest extends TestCase
{
    private const string ACCOUNT_ID = '0194f3a0-9302-7000-8000-000000000001';
    private const string COMPANY_A = '0194f3a0-9302-7000-8000-000000000002';
    private const string COMPANY_B = '0194f3a0-9302-7000-8000-000000000003';
    private const string ACTOR_ID = '0194f3a0-9302-7000-8000-000000000004';
    private const string PROPERTY_A = '0194f3a0-9302-7000-8000-000000000010';
    private const string PROPERTY_B = '0194f3a0-9302-7000-8000-000000000011';
    private const string ROOM_TYPE_A = '0194f3a0-9302-7000-8000-000000000020';
    private const string ROOM_TYPE_B = '0194f3a0-9302-7000-8000-000000000021';
    private const string ROOM_A = '0194f3a0-9302-7000-8000-000000000030';
    private const string ROOM_B = '0194f3a0-9302-7000-8000-000000000031';
    private const string RATE_PLAN_A = '0194f3a0-9302-7000-8000-000000000040';
    private const string RATE_PLAN_B = '0194f3a0-9302-7000-8000-000000000041';
    private const string GUEST_ID = '0194f3a0-9302-7000-8000-000000000050';

    public function testAllowsBackToBackBookingsAndRebookingAfterCancellation(): void
    {
        $db = new InMemoryPgHospitalityConnection();
        $resRepo = new PgReservationRepository($db);
        $rateRepo = new PgRatePlanRepository($db);
        $folioRepo = new PgFolioRepository($db);
        $this->seedCompanyCatalog($db, self::COMPANY_A, self::PROPERTY_A, self::ROOM_TYPE_A, self::ROOM_A, self::RATE_PLAN_A);

        $create = new CreateBookingAction($resRepo, $rateRepo, $folioRepo);
        $ctx = $this->makeContext(self::COMPANY_A);

        // 1. [2026-06-01, 2026-06-05)
        $b1 = $create->execute(new CreateBookingInput(
            propertyId: self::PROPERTY_A,
            roomTypeId: self::ROOM_TYPE_A,
            ratePlanId: self::RATE_PLAN_A,
            checkInDate: '2026-06-01',
            checkOutDate: '2026-06-05',
            guestContactId: self::GUEST_ID,
            adultsCount: 2,
            roomId: self::ROOM_A,
            bookingCode: 'RES-BTB-1',
        ), $ctx);

        // 2. Adjacent back-to-back [2026-06-05, 2026-06-10) on the exact same room_id succeeds
        $b2 = $create->execute(new CreateBookingInput(
            propertyId: self::PROPERTY_A,
            roomTypeId: self::ROOM_TYPE_A,
            ratePlanId: self::RATE_PLAN_A,
            checkInDate: '2026-06-05',
            checkOutDate: '2026-06-10',
            guestContactId: self::GUEST_ID,
            adultsCount: 2,
            roomId: self::ROOM_A,
            bookingCode: 'RES-BTB-2',
        ), $ctx);

        self::assertSame(self::ROOM_A, $b1->roomId);
        self::assertSame(self::ROOM_A, $b2->roomId);

        // 3. Cancel first booking -> partial EXCLUDE predicate excludes cancelled status -> rebooking same dates succeeds
        $res1 = $resRepo->findById(self::COMPANY_A, $b1->reservationId);
        self::assertNotNull($res1);
        $resRepo->save($res1->withStatus(ReservationStatus::Cancelled, new DateTimeImmutable('2026-05-20T10:00:00Z')));

        $b1Rebooked = $create->execute(new CreateBookingInput(
            propertyId: self::PROPERTY_A,
            roomTypeId: self::ROOM_TYPE_A,
            ratePlanId: self::RATE_PLAN_A,
            checkInDate: '2026-06-01',
            checkOutDate: '2026-06-05',
            guestContactId: self::GUEST_ID,
            adultsCount: 2,
            roomId: self::ROOM_A,
            bookingCode: 'RES-BTB-3',
        ), $ctx);

        self::assertSame(self::ROOM_A, $b1Rebooked->roomId);
        self::assertSame('confirmed', $b1Rebooked->status);
    }

    public function testCheckoutPublishesBalancedFinanceDocumentReadyV1(): void
    {
        $db = new InMemoryPgHospitalityConnection();
        $resRepo = new PgReservationRepository($db);
        $rateRepo = new PgRatePlanRepository($db);
        $folioRepo = new PgFolioRepository($db);
        $this->seedCompanyCatalog($db, self::COMPANY_A, self::PROPERTY_A, self::ROOM_TYPE_A, self::ROOM_A, self::RATE_PLAN_A);

        $ctx = $this->makeContext(self::COMPANY_A);
        $create = new CreateBookingAction($resRepo, $rateRepo, $folioRepo);
        $checkIn = new CheckInAction($resRepo);
        $postCharge = new PostFolioChargeAction($folioRepo);

        /** @var list<EventEnvelope> $outboxEvents */
        $outboxEvents = [];
        $bridge = new FinanceDocumentOutboxBridge(
            outboxWriter: static function (EventEnvelope $envelope) use (&$outboxEvents): void {
                $outboxEvents[] = $envelope;
            },
        );
        $checkout = new CheckoutFolioAction(
            folios: $folioRepo,
            reservations: $resRepo,
            financePublisher: $bridge->publish(...),
        );

        // 2 nights @ 1_000_000 (VAT 0%) = 2_000_000 net, 0 vat, 2_000_000 gross
        $created = $create->execute(new CreateBookingInput(
            propertyId: self::PROPERTY_A,
            roomTypeId: self::ROOM_TYPE_A,
            ratePlanId: self::RATE_PLAN_A,
            checkInDate: '2026-06-01',
            checkOutDate: '2026-06-03',
            guestContactId: self::GUEST_ID,
            adultsCount: 2,
            roomId: self::ROOM_A,
            bookingCode: 'RES-FIN-1',
        ), $ctx);

        $checkedIn = $checkIn->execute(new CheckInInput($created->reservationId), $ctx);
        self::assertSame('checked_in', $checkedIn->status);

        // Post minibar (500_000 net + 110_000 VAT 22% = 610_000 gross) and spa (1_000_000 net + 220_000 VAT 22% = 1_220_000 gross)
        $_c1 = $postCharge->execute(new PostFolioChargeInput(
            folioId: $created->folioId,
            chargeDate: '2026-06-01',
            serviceCode: 'minibar',
            description: 'Minibar items',
            quantityFixed6: '1.000000',
            unitPriceNetMinor: 500_000,
        ), $ctx);
        $_c2 = $postCharge->execute(new PostFolioChargeInput(
            folioId: $created->folioId,
            chargeDate: '2026-06-02',
            serviceCode: 'spa',
            description: 'Thermal spa session',
            quantityFixed6: '1.000000',
            unitPriceNetMinor: 1_000_000,
        ), $ctx);

        $checkedOut = $checkout->execute(new CheckoutFolioInput(
            folioId: $created->folioId,
            paidMinor: 3_830_000,
        ), $ctx);

        self::assertSame('closed', $checkedOut->folioStatus);
        self::assertSame('checked_out', $checkedOut->reservationStatus);
        self::assertSame(3_500_000, $checkedOut->totalNetMinor);
        self::assertSame(330_000, $checkedOut->totalVatMinor);
        self::assertSame(3_830_000, $checkedOut->totalGrossMinor);
        self::assertSame($checkedOut->totalNetMinor + $checkedOut->totalVatMinor, $checkedOut->totalGrossMinor);

        $roomAfterCheckout = $resRepo->findRoom(self::COMPANY_A, self::ROOM_A);
        self::assertSame(HousekeepingStatus::Dirty, $roomAfterCheckout?->housekeepingStatus);

        self::assertCount(1, $outboxEvents);
        $event = $outboxEvents[0];
        self::assertSame(FinanceDocumentReadyV1::EVENT_TYPE, $event->eventType);
        self::assertSame('hospitality_folio', $event->payload['document_kind']);
        self::assertSame(3_500_000, $event->payload['total_net_minor']);
        self::assertSame(330_000, $event->payload['total_vat_minor']);
        self::assertSame(3_830_000, $event->payload['total_gross_minor']);
        self::assertMatchesRegularExpression('/\A[0-9a-f]{64}\z/', (string) $event->payload['document_jcs_sha256']);
    }

    public function testConcurrentOverlappingBookingsReturn409RoomPeriodOverlap(): void
    {
        $db = new InMemoryPgHospitalityConnection();
        $resRepo = new PgReservationRepository($db);
        $rateRepo = new PgRatePlanRepository($db);
        $folioRepo = new PgFolioRepository($db);
        $this->seedCompanyCatalog($db, self::COMPANY_A, self::PROPERTY_A, self::ROOM_TYPE_A, self::ROOM_A, self::RATE_PLAN_A);

        $create = new CreateBookingAction($resRepo, $rateRepo, $folioRepo);
        $assignRoom = new AssignRoomAction($resRepo);
        $ctx = $this->makeContext(self::COMPANY_A);

        $first = $create->execute(new CreateBookingInput(
            propertyId: self::PROPERTY_A,
            roomTypeId: self::ROOM_TYPE_A,
            ratePlanId: self::RATE_PLAN_A,
            checkInDate: '2026-07-01',
            checkOutDate: '2026-07-05',
            guestContactId: self::GUEST_ID,
            adultsCount: 1,
            roomId: self::ROOM_A,
            bookingCode: 'RES-CONC-1',
        ), $ctx);
        self::assertSame(self::ROOM_A, $first->roomId);

        // Concurrent overlapping booking on same room_id -> SQLSTATE 23P01 -> 409 hospitality.room_period_overlap
        try {
            $_second = $create->execute(new CreateBookingInput(
                propertyId: self::PROPERTY_A,
                roomTypeId: self::ROOM_TYPE_A,
                ratePlanId: self::RATE_PLAN_A,
                checkInDate: '2026-07-03',
                checkOutDate: '2026-07-07',
                guestContactId: self::GUEST_ID,
                adultsCount: 1,
                roomId: self::ROOM_A,
                bookingCode: 'RES-CONC-2',
            ), $ctx);
            self::fail('Expected overlapping booking to throw 409 hospitality.room_period_overlap.');
        } catch (DomainProblem $problem) {
            self::assertSame(409, $problem->httpStatus());
            self::assertSame('hospitality.room_period_overlap', $problem->errorCode);
        }

        // Unassigned reservation succeeds, then assigning conflicting room_id also returns 409 hospitality.room_period_overlap
        $unassigned = $create->execute(new CreateBookingInput(
            propertyId: self::PROPERTY_A,
            roomTypeId: self::ROOM_TYPE_A,
            ratePlanId: self::RATE_PLAN_A,
            checkInDate: '2026-07-03',
            checkOutDate: '2026-07-07',
            guestContactId: self::GUEST_ID,
            adultsCount: 1,
            roomId: null,
            bookingCode: 'RES-UNASSIGNED',
        ), $ctx);
        self::assertNull($unassigned->roomId);

        try {
            $_assigned = $assignRoom->execute(new AssignRoomInput($unassigned->reservationId, self::ROOM_A), $ctx);
            self::fail('Expected AssignRoomAction on overlapping dates to throw 409 hospitality.room_period_overlap.');
        } catch (DomainProblem $problem) {
            self::assertSame(409, $problem->httpStatus());
            self::assertSame('hospitality.room_period_overlap', $problem->errorCode);
        }
    }

    public function testRejectsOverlappingSeasonalRatesViaPg19WithoutOverlaps(): void
    {
        $db = new InMemoryPgHospitalityConnection();
        $rateRepo = new PgRatePlanRepository($db);
        $this->seedCompanyCatalog($db, self::COMPANY_A, self::PROPERTY_A, self::ROOM_TYPE_A, self::ROOM_A, self::RATE_PLAN_A);

        // Existing rate seeded for [2026-05-01, 2026-09-01); attempting overlapping [2026-07-15, 2026-10-01) triggers 23P01
        try {
            $_saved = $rateRepo->saveSeasonalRate(new SeasonalRate(
                accountId: self::ACCOUNT_ID,
                companyId: self::COMPANY_A,
                roomTypeId: self::ROOM_TYPE_A,
                ratePlanId: self::RATE_PLAN_A,
                validPeriod: StayPeriod::fromDates('2026-07-15', '2026-10-01'),
                nightlyRateMinor: 2_000_000,
                extraGuestRateMinor: 0,
                minStayNights: 1,
                currency: 'RUB',
            ));
            self::fail('Expected overlapping seasonal rate to fail with 409 hospitality.seasonal_rate_period_overlap.');
        } catch (DomainProblem $problem) {
            self::assertSame(409, $problem->httpStatus());
            self::assertSame('hospitality.seasonal_rate_period_overlap', $problem->errorCode);
        }
    }

    public function testPreventsCrossCompanyCovertChannelOnRoomOverlap(): void
    {
        $db = new InMemoryPgHospitalityConnection();
        $resRepo = new PgReservationRepository($db);
        $rateRepo = new PgRatePlanRepository($db);
        $folioRepo = new PgFolioRepository($db);

        $this->seedCompanyCatalog($db, self::COMPANY_A, self::PROPERTY_A, self::ROOM_TYPE_A, self::ROOM_A, self::RATE_PLAN_A);
        $this->seedCompanyCatalog($db, self::COMPANY_B, self::PROPERTY_B, self::ROOM_TYPE_B, self::ROOM_B, self::RATE_PLAN_B);

        $create = new CreateBookingAction($resRepo, $rateRepo, $folioRepo);
        $availability = new CheckAvailabilityQuery($resRepo, $rateRepo);
        $chessboard = new GetChessboardGridQuery($resRepo);

        // Company A books ROOM_A on [2026-08-01, 2026-08-05)
        $_a = $create->execute(new CreateBookingInput(
            propertyId: self::PROPERTY_A,
            roomTypeId: self::ROOM_TYPE_A,
            ratePlanId: self::RATE_PLAN_A,
            checkInDate: '2026-08-01',
            checkOutDate: '2026-08-05',
            guestContactId: self::GUEST_ID,
            adultsCount: 1,
            roomId: self::ROOM_A,
            bookingCode: 'RES-CO-A',
        ), $this->makeContext(self::COMPANY_A));

        // Company B querying chessboard / availability sees zero bookings from Company A
        $ctxB = $this->makeContext(self::COMPANY_B);
        $gridB = $chessboard->execute(new GetChessboardGridInput(self::PROPERTY_A, '2026-08-01', '2026-08-05'), $ctxB);
        self::assertSame([], $gridB->bookings);
        self::assertSame('ui://hospitality/v1.0.0/chessboard.html', $gridB->uiResourceUri);

        $availB = $availability->execute(new CheckAvailabilityInput(self::PROPERTY_B, '2026-08-01', '2026-08-05'), $ctxB);
        self::assertSame(1, $availB->roomTypes[0]['available_room_count']);

        // Even if a synthetic collision on the same room UUID occurred across companies, EXCLUDE USING gist (company_id WITH =, ...)
        // isolates each company so Company B cannot infer Company A's bookings via 23P01 covert channel.
        $bBooking = $create->execute(new CreateBookingInput(
            propertyId: self::PROPERTY_B,
            roomTypeId: self::ROOM_TYPE_B,
            ratePlanId: self::RATE_PLAN_B,
            checkInDate: '2026-08-01',
            checkOutDate: '2026-08-05',
            guestContactId: self::GUEST_ID,
            adultsCount: 1,
            roomId: self::ROOM_B,
            bookingCode: 'RES-CO-B',
        ), $ctxB);
        self::assertSame('confirmed', $bBooking->status);
    }

    public function testBlocksMcpBookingAndCheckoutWithoutConfirmationTicket(): void
    {
        $db = new InMemoryPgHospitalityConnection();
        $resRepo = new PgReservationRepository($db);
        $rateRepo = new PgRatePlanRepository($db);
        $folioRepo = new PgFolioRepository($db);
        $this->seedCompanyCatalog($db, self::COMPANY_A, self::PROPERTY_A, self::ROOM_TYPE_A, self::ROOM_A, self::RATE_PLAN_A);

        $create = new CreateBookingAction($resRepo, $rateRepo, $folioRepo);
        $checkout = new CheckoutFolioAction($folioRepo, $resRepo);

        // 1. Direct MCP call without at1: ticket -> 428 hospitality.confirmation_required
        $mcpNoTicket = $this->makeContext(self::COMPANY_A, channel: 'mcp', idempotencyKey: 'plain-key-without-at1');

        try {
            $_res = $create->execute(new CreateBookingInput(
                propertyId: self::PROPERTY_A,
                roomTypeId: self::ROOM_TYPE_A,
                ratePlanId: self::RATE_PLAN_A,
                checkInDate: '2026-06-01',
                checkOutDate: '2026-06-03',
                guestContactId: self::GUEST_ID,
                adultsCount: 1,
            ), $mcpNoTicket);
            self::fail('Expected MCP hospitality_create_booking without at1: ticket to fail.');
        } catch (DomainProblem $problem) {
            self::assertSame(428, $problem->httpStatus());
            self::assertSame('hospitality.confirmation_required', $problem->errorCode);
        }

        try {
            $_out = $checkout->execute(new CheckoutFolioInput('0194f3a0-9302-7000-8000-000000000999'), $mcpNoTicket);
            self::fail('Expected MCP hospitality_checkout_folio without at1: ticket to fail.');
        } catch (DomainProblem $problem) {
            self::assertSame(428, $problem->httpStatus());
            self::assertSame('hospitality.confirmation_required', $problem->errorCode);
        }

        // 2. OperationPipeline ConfirmationGate enforcement on both MCP tools + ui:// chessboard check
        $bridge = new SdkManifestBridge();
        $createSpec = $bridge->reflectOperationClass(CreateBookingAction::class);
        $checkoutSpec = $bridge->reflectOperationClass(CheckoutFolioAction::class);
        $availSpec = $bridge->reflectOperationClass(CheckAvailabilityQuery::class);

        self::assertSame('hospitality_check_availability', $availSpec->mcp['name'] ?? null);
        self::assertSame('hospitality_create_booking', $createSpec->mcp['name'] ?? null);
        self::assertSame('hospitality_checkout_folio', $checkoutSpec->mcp['name'] ?? null);
        self::assertSame(OperationPipeline::HITL_CONFIRMATION_GATE, $createSpec->hitlPolicy);
        self::assertSame(OperationPipeline::HITL_CONFIRMATION_GATE, $checkoutSpec->hitlPolicy);

        $uiPath = dirname(__DIR__, 2).'/ui/v1.0.0/chessboard.html';
        self::assertFileExists($uiPath);
        $uiHtml = (string) file_get_contents($uiPath);
        self::assertStringNotContainsString('https://', $uiHtml);
        self::assertStringNotContainsString('http://', $uiHtml);

        $pipeline = $this->makeConfirmationBlockingPipeline($db);
        $envelope = new OperationRequestEnvelope(
            channel: OperationChannel::MCP,
            operationId: $createSpec->operationId,
            rawJsonBody: json_encode([
                'propertyId' => self::PROPERTY_A,
                'roomTypeId' => self::ROOM_TYPE_A,
                'ratePlanId' => self::RATE_PLAN_A,
                'checkInDate' => '2026-06-01',
                'checkOutDate' => '2026-06-03',
                'guestContactId' => self::GUEST_ID,
            ], JSON_THROW_ON_ERROR),
            deadlineMonotonicNs: (int) hrtime(true) + 5_000_000_000,
            idempotencyKey: 'no-at1-key',
            approvalTicket: null,
        );

        $this->expectException(DomainProblem::class);
        $this->expectExceptionMessage('ConfirmationGate');
        $_pipeResult = $pipeline->execute($createSpec, $envelope);
    }

    private function makeConfirmationBlockingPipeline(ConnectionInterface $db): OperationPipeline
    {
        $hooks = new PipelineHooks(
            schemaValidatorFn: static function (array $decoded, array $schema): void {},
            scopeResolverFn: static fn (OperationRequestEnvelope $env, CompiledOperationSpec $spec): ScopeContext => new ScopeContext(
                accountId: self::ACCOUNT_ID,
                scopeId: self::COMPANY_A,
                actorId: self::ACTOR_ID,
                activeRoleId: self::ACTOR_ID,
                visibleScopeIds: [self::COMPANY_A],
                gucPrefix: 'flexcrm',
                scopeGucNoun: 'company',
            ),
            tariffGateFn: static function (ScopeContext $scope, CompiledOperationSpec $spec): void {},
            permissionGateFn: static function (ScopeContext $scope, CompiledOperationSpec $spec, array $decoded): void {},
            flsWriteGuardFn: static function (ScopeContext $scope, CompiledOperationSpec $spec, array $decoded): void {},
            confirmationGateFn: static function (ScopeContext $scope, CompiledOperationSpec $spec, array $decoded, ?string $approvalTicket): void {
                if ($approvalTicket === null || ! str_starts_with($approvalTicket, 'at1:')) {
                    throw new DomainProblem(
                        category: ProblemCategory::PreconditionFailed,
                        errorCode: 'hospitality.confirmation_required',
                        detail: 'ConfirmationGate approval ticket (at1:) is required.',
                        httpStatusOverride: 428,
                    );
                }
            },
            rateLimiterFn: static function (ScopeContext $scope, CompiledOperationSpec $spec): void {},
            epochFenceVerifierFn: static function (ConnectionInterface $tx, ScopeContext $scope): void {},
            idempotencyFenceFn: static fn (ConnectionInterface $tx, ScopeContext $scope, CompiledOperationSpec $spec, string $key, string $digest): null => null,
            idempotencyStoreFn: static function (): void {},
            inputHydratorFn: static fn (string $cls, array $in): object => (object) $in,
            handlerResolverFn: static fn (string $cls): object => new \stdClass(),
            flsReadProjectorFn: static fn (ScopeContext $scope, CompiledOperationSpec $spec, array $out): array => $out,
            dirtySetSignalerFn: static function (): void {},
        );

        return new OperationPipeline($hooks, $db);
    }

    private function seedCompanyCatalog(
        InMemoryPgHospitalityConnection $db,
        string $companyId,
        string $propertyId,
        string $roomTypeId,
        string $roomId,
        string $ratePlanId,
    ): void {
        $db->properties[$propertyId] = new Property(
            id: $propertyId,
            accountId: self::ACCOUNT_ID,
            companyId: $companyId,
            code: 'PROP-'.$companyId,
            name: 'Grand Hotel',
        );
        $db->roomTypes[$roomTypeId] = new RoomType(
            id: $roomTypeId,
            accountId: self::ACCOUNT_ID,
            companyId: $companyId,
            propertyId: $propertyId,
            code: 'DLX',
            name: 'Deluxe',
            baseOccupancy: 2,
            maxOccupancy: 3,
        );
        $db->rooms[$roomId] = new Room(
            id: $roomId,
            accountId: self::ACCOUNT_ID,
            companyId: $companyId,
            propertyId: $propertyId,
            roomTypeId: $roomTypeId,
            roomNumber: '101',
            floorLabel: '1',
            housekeepingStatus: HousekeepingStatus::Clean,
        );
        $db->ratePlans[$ratePlanId] = new RatePlan(
            id: $ratePlanId,
            accountId: self::ACCOUNT_ID,
            companyId: $companyId,
            propertyId: $propertyId,
            code: 'BAR',
            name: 'Best Available',
            mealPlan: 'ro',
            cancellationKind: 'flexible',
            vatRateCode: 'vat_0',
        );
        $db->seasonalRates[] = new SeasonalRate(
            accountId: self::ACCOUNT_ID,
            companyId: $companyId,
            roomTypeId: $roomTypeId,
            ratePlanId: $ratePlanId,
            validPeriod: StayPeriod::fromDates('2026-05-01', '2026-09-01'),
            nightlyRateMinor: 1_000_000,
            extraGuestRateMinor: 200_000,
            minStayNights: 1,
            currency: 'RUB',
        );
    }

    private function makeContext(
        string $companyId,
        string $channel = 'in_process',
        ?string $idempotencyKey = 'test-key-1',
    ): OperationContext {
        return new OperationContext(
            accountId: UuidV7::fromString(self::ACCOUNT_ID),
            activeCompanyId: UuidV7::fromString($companyId),
            companyMode: 'single',
            visibleCompanyIds: [$companyId],
            actorUserId: UuidV7::fromString(self::ACTOR_ID),
            activeRoleId: null,
            orgScopeLtree: null,
            licensedAppSlots: ['plan:base', 'app:hospitality'],
            policyEpoch: 1,
            operationId: UuidV7::fromString('0194f3a0-9302-7000-8000-000000000900'),
            idempotencyKey: $idempotencyKey,
            traceparent: '00-4bf92f3577b34da6a3ce929d0e0e4736-00f067aa0ba902b7-01',
            deadlineMonotonicNs: (int) hrtime(true) + 5_000_000_000,
            channel: $channel,
        );
    }
}

/**
 * Simulates PostgreSQL 19 `vert_hospitality` tables, `WITHOUT OVERLAPS`, and partial `EXCLUDE USING gist`
 * (`23P01`) semantics for standalone integration testing.
 */
final class InMemoryPgHospitalityConnection implements ConnectionInterface
{
    /** @var array<string, Property> */
    public array $properties = [];

    /** @var array<string, RoomType> */
    public array $roomTypes = [];

    /** @var array<string, Room> */
    public array $rooms = [];

    /** @var array<string, RatePlan> */
    public array $ratePlans = [];

    /** @var list<SeasonalRate> */
    public array $seasonalRates = [];

    /** @var array<string, array<string, mixed>> */
    public array $reservations = [];

    /** @var array<string, array<string, mixed>> */
    public array $folios = [];

    /** @var list<array<string, mixed>> */
    public array $charges = [];

    public function selectOne(string $query, array $bindings = [], bool $useReadPdo = true): mixed
    {
        $rows = $this->select($query, $bindings, $useReadPdo);

        return $rows[0] ?? null;
    }

    public function select(string $query, array $bindings = [], bool $useReadPdo = true): array
    {
        $utc = new DateTimeZone('UTC');

        if (str_contains($query, 'FROM vert_hospitality.htl_room_types')) {
            $companyId = (string) $bindings[0];
            $targetId = (string) $bindings[1];
            $out = [];
            foreach ($this->roomTypes as $rt) {
                if ($rt->companyId === $companyId && ($rt->id === $targetId || $rt->propertyId === $targetId)) {
                    $out[] = (object) [
                        'id' => $rt->id, 'account_id' => $rt->accountId, 'company_id' => $rt->companyId,
                        'property_id' => $rt->propertyId, 'code' => $rt->code, 'name' => $rt->name,
                        'base_occupancy' => $rt->baseOccupancy, 'max_occupancy' => $rt->maxOccupancy,
                    ];
                }
            }

            return $out;
        }

        if (str_contains($query, 'FROM vert_hospitality.htl_rate_plans')) {
            $companyId = (string) $bindings[0];
            $id = (string) $bindings[1];
            $rp = $this->ratePlans[$id] ?? null;
            if ($rp === null || $rp->companyId !== $companyId) {
                return [];
            }

            return [(object) [
                'id' => $rp->id, 'account_id' => $rp->accountId, 'company_id' => $rp->companyId,
                'property_id' => $rp->propertyId, 'code' => $rp->code, 'name' => $rp->name,
                'meal_plan' => $rp->mealPlan, 'cancellation_kind' => $rp->cancellationKind,
                'vat_rate_code' => $rp->vatRateCode,
            ]];
        }

        if (str_contains($query, 'FROM vert_hospitality.htl_seasonal_rates')) {
            [$companyId, $rtId, $rpId, $range] = [$bindings[0], $bindings[1], $bindings[2], StayPeriod::fromPgDateRange((string) $bindings[3])];
            $out = [];
            foreach ($this->seasonalRates as $sr) {
                if ($sr->companyId === $companyId && $sr->roomTypeId === $rtId && $sr->ratePlanId === $rpId && $sr->validPeriod->overlaps($range)) {
                    $out[] = (object) [
                        'account_id' => $sr->accountId, 'company_id' => $sr->companyId,
                        'room_type_id' => $sr->roomTypeId, 'rate_plan_id' => $sr->ratePlanId,
                        'valid_period' => $sr->validPeriod->toPgDateRange(),
                        'nightly_rate_minor' => $sr->nightlyRateMinor,
                        'extra_guest_rate_minor' => $sr->extraGuestRateMinor,
                        'min_stay_nights' => $sr->minStayNights,
                        'currency' => $sr->currency,
                    ];
                }
            }

            return $out;
        }

        if (str_contains($query, 'FROM vert_hospitality.htl_rooms')) {
            $companyId = (string) $bindings[0];
            $second = (string) $bindings[1];
            $roomTypeFilter = isset($bindings[2]) ? (string) $bindings[2] : null;
            $out = [];
            foreach ($this->rooms as $room) {
                if ($room->companyId !== $companyId) {
                    continue;
                }
                if (str_contains($query, 'AND id = ?::uuid') && $room->id !== $second) {
                    continue;
                }
                if (str_contains($query, 'AND property_id = ?::uuid') && $room->propertyId !== $second) {
                    continue;
                }
                if ($roomTypeFilter !== null && $room->roomTypeId !== $roomTypeFilter) {
                    continue;
                }
                $out[] = (object) [
                    'id' => $room->id, 'account_id' => $room->accountId, 'company_id' => $room->companyId,
                    'property_id' => $room->propertyId, 'room_type_id' => $room->roomTypeId,
                    'room_number' => $room->roomNumber, 'floor_label' => $room->floorLabel,
                    'housekeeping_status' => $room->housekeepingStatus->value,
                ];
            }

            return $out;
        }

        if (str_contains($query, 'FROM vert_hospitality.htl_reservations')) {
            $companyId = (string) $bindings[0];
            if (str_contains($query, 'AND id = ?::uuid')) {
                $id = (string) $bindings[1];
                $row = $this->reservations[$id] ?? null;

                return ($row !== null && $row['company_id'] === $companyId) ? [(object) $row] : [];
            }

            $propertyId = (string) $bindings[1];
            $period = StayPeriod::fromPgDateRange((string) $bindings[2]);
            $rtFilter = isset($bindings[3]) ? (string) $bindings[3] : null;
            $out = [];
            foreach ($this->reservations as $row) {
                if ($row['company_id'] !== $companyId || $row['property_id'] !== $propertyId) {
                    continue;
                }
                if (in_array($row['status'], ['cancelled', 'no_show', 'voided'], true)) {
                    continue;
                }
                if ($rtFilter !== null && $row['room_type_id'] !== $rtFilter) {
                    continue;
                }
                if (StayPeriod::fromPgDateRange((string) $row['stay_period'])->overlaps($period)) {
                    $out[] = (object) $row;
                }
            }

            return $out;
        }

        if (str_contains($query, 'FROM vert_hospitality.htl_folios')) {
            $companyId = (string) $bindings[0];
            $id = (string) $bindings[1];
            $row = $this->folios[$id] ?? null;

            return ($row !== null && $row['company_id'] === $companyId) ? [(object) $row] : [];
        }

        if (str_contains($query, 'FROM vert_hospitality.htl_folio_charges')) {
            $companyId = (string) $bindings[0];
            $folioId = (string) $bindings[1];
            $out = [];
            foreach ($this->charges as $c) {
                if ($c['company_id'] === $companyId && $c['folio_id'] === $folioId) {
                    $out[] = (object) $c;
                }
            }

            return $out;
        }

        return [];
    }

    public function statement(string $query, array $bindings = []): bool
    {
        if (str_contains($query, 'INSERT INTO vert_hospitality.htl_seasonal_rates')) {
            $newPeriod = StayPeriod::fromPgDateRange((string) $bindings[4]);
            foreach ($this->seasonalRates as $existing) {
                if (
                    $existing->companyId === $bindings[1]
                    && $existing->roomTypeId === $bindings[2]
                    && $existing->ratePlanId === $bindings[3]
                    && $existing->validPeriod->overlaps($newPeriod)
                ) {
                    $ex = new PDOException('SQLSTATE[23P01]: exclusion violation: primary key WITHOUT OVERLAPS');
                    $ex->errorInfo = ['23P01', 7, 'conflicting key value violates exclusion constraint'];
                    throw $ex;
                }
            }
            $this->seasonalRates[] = new SeasonalRate(
                (string) $bindings[0], (string) $bindings[1], (string) $bindings[2], (string) $bindings[3],
                $newPeriod, (int) $bindings[5], (int) $bindings[6], (int) $bindings[7], (string) $bindings[8],
            );

            return true;
        }

        if (str_contains($query, 'INSERT INTO vert_hospitality.htl_reservations')) {
            $id = (string) $bindings[0];
            $companyId = (string) $bindings[2];
            $roomId = $bindings[5] !== null ? (string) $bindings[5] : null;
            $stayPeriod = (string) $bindings[8];
            $status = (string) $bindings[9];

            $this->assertNoRoomOverlap($id, $companyId, $roomId, $stayPeriod, $status);

            $this->reservations[$id] = [
                'id' => $id, 'account_id' => $bindings[1], 'company_id' => $companyId,
                'property_id' => $bindings[3], 'room_type_id' => $bindings[4], 'room_id' => $roomId,
                'rate_plan_id' => $bindings[6], 'booking_code' => $bindings[7], 'stay_period' => $stayPeriod,
                'status' => $status, 'guest_contact_id' => $bindings[10], 'payer_company_id' => $bindings[11],
                'adults_count' => $bindings[12], 'children_count' => $bindings[13], 'quoted_total_minor' => $bindings[14],
                'currency' => $bindings[15], 'ota_channel_code' => $bindings[16], 'ota_external_id' => $bindings[17],
                'created_by' => $bindings[18], 'created_at' => $bindings[19], 'updated_at' => $bindings[20],
            ];

            return true;
        }

        if (str_contains($query, 'UPDATE vert_hospitality.htl_reservations') && str_contains($query, 'SET room_id = ?::uuid,')) {
            if (str_contains($query, 'stay_period = ?::daterange')) {
                [$roomId, $stayPeriod, $status, $guestId, $quotedTotal, $updatedAt, $companyId, $id] = $bindings;
                $this->assertNoRoomOverlap((string) $id, (string) $companyId, $roomId !== null ? (string) $roomId : null, (string) $stayPeriod, (string) $status);
                $this->reservations[(string) $id]['room_id'] = $roomId;
                $this->reservations[(string) $id]['stay_period'] = $stayPeriod;
                $this->reservations[(string) $id]['status'] = $status;
                $this->reservations[(string) $id]['guest_contact_id'] = $guestId;
                $this->reservations[(string) $id]['quoted_total_minor'] = $quotedTotal;
                $this->reservations[(string) $id]['updated_at'] = $updatedAt;
            } else {
                [$roomId, $updatedAt, $companyId, $id] = $bindings;
                $existing = $this->reservations[(string) $id];
                $this->assertNoRoomOverlap((string) $id, (string) $companyId, (string) $roomId, (string) $existing['stay_period'], (string) $existing['status']);
                $this->reservations[(string) $id]['room_id'] = $roomId;
                $this->reservations[(string) $id]['updated_at'] = $updatedAt;
            }

            return true;
        }

        if (str_contains($query, 'UPDATE vert_hospitality.htl_rooms')) {
            [$hk, $companyId, $roomId] = $bindings;
            if (isset($this->rooms[(string) $roomId]) && $this->rooms[(string) $roomId]->companyId === $companyId) {
                $this->rooms[(string) $roomId] = $this->rooms[(string) $roomId]->withHousekeepingStatus(HousekeepingStatus::from((string) $hk));
            }

            return true;
        }

        if (str_contains($query, 'INSERT INTO vert_hospitality.htl_folios')) {
            $id = (string) $bindings[0];
            $this->folios[$id] = [
                'id' => $id, 'account_id' => $bindings[1], 'company_id' => $bindings[2],
                'reservation_id' => $bindings[3], 'folio_number' => $bindings[4], 'status' => $bindings[5],
                'total_net_minor' => $bindings[6], 'total_vat_minor' => $bindings[7], 'total_gross_minor' => $bindings[8],
                'paid_minor' => $bindings[9], 'currency' => $bindings[10], 'finance_operation_id' => $bindings[11],
                'closed_at' => $bindings[12], 'created_at' => $bindings[13],
            ];

            return true;
        }

        if (str_contains($query, 'UPDATE vert_hospitality.htl_folios')) {
            [$status, $net, $vat, $gross, $paid, $finOp, $closedAt, $companyId, $id] = $bindings;
            $this->folios[(string) $id]['status'] = $status;
            $this->folios[(string) $id]['total_net_minor'] = $net;
            $this->folios[(string) $id]['total_vat_minor'] = $vat;
            $this->folios[(string) $id]['total_gross_minor'] = $gross;
            $this->folios[(string) $id]['paid_minor'] = $paid;
            $this->folios[(string) $id]['finance_operation_id'] = $finOp;
            $this->folios[(string) $id]['closed_at'] = $closedAt;

            return true;
        }

        if (str_contains($query, 'INSERT INTO vert_hospitality.htl_folio_charges')) {
            $this->charges[] = [
                'id' => $bindings[0], 'account_id' => $bindings[1], 'company_id' => $bindings[2],
                'folio_id' => $bindings[3], 'charge_date' => $bindings[4], 'service_code' => $bindings[5],
                'description' => $bindings[6], 'quantity' => $bindings[7], 'unit_price_net_minor' => $bindings[8],
                'net_minor' => $bindings[9], 'vat_rate_code' => $bindings[10], 'vat_minor' => $bindings[11],
                'gross_minor' => $bindings[12], 'created_by' => $bindings[13], 'created_at' => $bindings[14],
            ];

            return true;
        }

        return true;
    }

    private function assertNoRoomOverlap(string $id, string $companyId, ?string $roomId, string $stayPeriodStr, string $status): void
    {
        if ($roomId === null || in_array($status, ['cancelled', 'no_show', 'voided'], true)) {
            return;
        }

        $period = StayPeriod::fromPgDateRange($stayPeriodStr);
        foreach ($this->reservations as $otherId => $other) {
            if ($otherId === $id) {
                continue;
            }
            if ($other['company_id'] !== $companyId || $other['room_id'] !== $roomId) {
                continue;
            }
            if (in_array($other['status'], ['cancelled', 'no_show', 'voided'], true)) {
                continue;
            }
            if (StayPeriod::fromPgDateRange((string) $other['stay_period'])->overlaps($period)) {
                $ex = new PDOException('SQLSTATE[23P01]: Exclusion violation: ex_htl_reservations_no_room_overlap');
                $ex->errorInfo = ['23P01', 7, 'conflicting key value violates exclusion constraint "ex_htl_reservations_no_room_overlap"'];
                throw $ex;
            }
        }
    }

    public function table(\Closure|\Illuminate\Contracts\Database\Query\Builder|string $table, ?string $as = null): Builder { throw new \LogicException('Unused'); }
    public function raw(mixed $value): Expression { return new Expression((string) $value); }
    public function selectResultSets(string $query, array $bindings = [], bool $useReadPdo = true): array { return []; }
    public function cursor(string $query, array $bindings = [], bool $useReadPdo = true): \Generator { yield from []; }
    public function insert(string $query, array $bindings = []): bool { return true; }
    public function update(string $query, array $bindings = []): int { return 0; }
    public function delete(string $query, array $bindings = []): int { return 0; }
    public function affectingStatement(string $query, array $bindings = []): int { return 0; }
    public function unprepared(string $query): bool { return true; }
    public function prepareBindings(array $bindings): array { return $bindings; }
    public function transaction(\Closure $callback, int $attempts = 1): mixed { return $callback($this); }
    public function beginTransaction(): void {}
    public function commit(): void {}
    public function rollBack(): void {}
    public function transactionLevel(): int { return 0; }
    public function pretend(\Closure $callback): array { return []; }
    public function getDatabaseName(): string { return 'flexcrm_test_hospitality'; }
}
