<?php

declare(strict_types=1);

namespace FlexCrm\Verticals\Hospitality\Tests\Unit;

use DateTimeImmutable;
use DateTimeZone;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexCrm\Sdk\Events\Finance\FinanceDocumentKind;
use FlexCrm\Sdk\Events\Finance\FinanceDocumentReadyV1;
use FlexCrm\Sdk\Events\Finance\VatRateCode;
use FlexCrm\Verticals\Hospitality\Application\Services\HospitalityFinanceDocumentMapper;
use FlexCrm\Verticals\Hospitality\Domain\Entities\Folio;
use FlexCrm\Verticals\Hospitality\Domain\Entities\FolioCharge;
use FlexCrm\Verticals\Hospitality\Domain\Entities\Reservation;
use FlexCrm\Verticals\Hospitality\Domain\ValueObjects\ReservationStatus;
use FlexCrm\Verticals\Hospitality\Domain\ValueObjects\StayPeriod;
use PHPUnit\Framework\TestCase;

final class HospitalityFinanceDocumentMapperTest extends TestCase
{
    private const string ACCOUNT_ID = '0194f3a0-9300-7000-8000-000000000101';
    private const string COMPANY_ID = '0194f3a0-9300-7000-8000-000000000102';
    private const string PROPERTY_ID = '0194f3a0-9300-7000-8000-000000000103';
    private const string ROOM_TYPE_ID = '0194f3a0-9300-7000-8000-000000000104';
    private const string ROOM_ID = '0194f3a0-9300-7000-8000-000000000105';
    private const string RATE_PLAN_ID = '0194f3a0-9300-7000-8000-000000000106';
    private const string RESERVATION_ID = '0194f3a0-9300-7000-8000-000000000107';
    private const string FOLIO_ID = '0194f3a0-9300-7000-8000-000000000108';
    private const string GUEST_CONTACT_ID = '0194f3a0-9300-7000-8000-000000000109';
    private const string PAYER_COMPANY_ID = '0194f3a0-9300-7000-8000-000000000110';
    private const string ACTOR_ID = '0194f3a0-9300-7000-8000-000000000111';
    private const string OP_ID = '0194f3a0-9300-7000-8000-000000000112';

    public function testMapsMixedVatFolioToBalancedFinanceDocumentReadyV1(): void
    {
        $now = new DateTimeImmutable('2026-06-05T12:00:00Z', new DateTimeZone('UTC'));
        $reservation = new Reservation(
            id: self::RESERVATION_ID,
            accountId: self::ACCOUNT_ID,
            companyId: self::COMPANY_ID,
            propertyId: self::PROPERTY_ID,
            roomTypeId: self::ROOM_TYPE_ID,
            roomId: self::ROOM_ID,
            ratePlanId: self::RATE_PLAN_ID,
            bookingCode: 'RES-2026-001',
            stayPeriod: StayPeriod::fromDates('2026-06-01', '2026-06-05'),
            status: ReservationStatus::CheckedOut,
            guestContactId: self::GUEST_CONTACT_ID,
            payerCompanyId: self::PAYER_COMPANY_ID,
            adultsCount: 2,
            childrenCount: 0,
            quotedTotalMinor: 4_000_000,
            currency: 'RUB',
            otaChannelCode: 'direct',
            otaExternalId: null,
            createdBy: self::ACTOR_ID,
            createdAt: $now,
            updatedAt: $now,
        );

        // 4_000_000 (accommodation VAT 0%) + 500_000 net / 110_000 vat (minibar VAT 22%) = 4_500_000 net + 110_000 vat = 4_610_000 gross
        $folio = new Folio(
            id: self::FOLIO_ID,
            accountId: self::ACCOUNT_ID,
            companyId: self::COMPANY_ID,
            reservationId: self::RESERVATION_ID,
            folioNumber: 'FOL-RES-2026-001',
            status: 'closed',
            totalNetMinor: 4_500_000,
            totalVatMinor: 110_000,
            totalGrossMinor: 4_610_000,
            paidMinor: 4_610_000,
            currency: 'RUB',
            financeOperationId: self::OP_ID,
            closedAt: $now,
            createdAt: $now,
        );

        $charges = [
            new FolioCharge(
                id: '0194f3a0-9300-7000-8000-000000000201',
                accountId: self::ACCOUNT_ID,
                companyId: self::COMPANY_ID,
                folioId: self::FOLIO_ID,
                chargeDate: '2026-06-01',
                serviceCode: 'accommodation',
                description: '4 nights Deluxe room',
                quantityFixed6: '4.000000',
                unitPriceNetMinor: 1_000_000,
                netMinor: 4_000_000,
                vatRateCode: VatRateCode::Vat0->value,
                vatMinor: 0,
                grossMinor: 4_000_000,
                createdBy: self::ACTOR_ID,
                createdAt: $now,
            ),
            new FolioCharge(
                id: '0194f3a0-9300-7000-8000-000000000202',
                accountId: self::ACCOUNT_ID,
                companyId: self::COMPANY_ID,
                folioId: self::FOLIO_ID,
                chargeDate: '2026-06-02',
                serviceCode: 'minibar',
                description: 'Minibar beverages',
                quantityFixed6: '1.000000',
                unitPriceNetMinor: 500_000,
                netMinor: 500_000,
                vatRateCode: VatRateCode::Vat22->value,
                vatMinor: 110_000,
                grossMinor: 610_000,
                createdBy: self::ACTOR_ID,
                createdAt: $now,
            ),
        ];

        $doc = (new HospitalityFinanceDocumentMapper())->mapToFinanceDocumentReadyV1(
            folio: $folio,
            reservation: $reservation,
            charges: $charges,
            operationId: self::OP_ID,
            idempotencyKey: 'checkout:01',
            documentDate: $now,
            counterpartyInn: '7707083893',
            counterpartyKpp: '770701001',
        );

        self::assertSame(FinanceDocumentReadyV1::EVENT_TYPE, 'core.finance.document_ready.v1');
        self::assertSame(FinanceDocumentKind::HospitalityFolio, $doc->documentKind);
        self::assertSame('hospitality', $doc->sourceModuleSlug);
        self::assertSame('urn:flex:entity:sales.company:'.self::PAYER_COMPANY_ID, $doc->counterpartyCompanyRef->toUrn());
        self::assertSame(4_500_000, $doc->totalNetMinor);
        self::assertSame(110_000, $doc->totalVatMinor);
        self::assertSame(4_610_000, $doc->totalGrossMinor);
        self::assertSame($doc->totalNetMinor + $doc->totalVatMinor, $doc->totalGrossMinor);
        self::assertCount(2, $doc->lines);
        self::assertSame(VatRateCode::Vat0, $doc->lines[0]->vatRateCode);
        self::assertSame(VatRateCode::Vat22, $doc->lines[1]->vatRateCode);
    }

    public function testRejectsEmptyChargesOnFinanceMapping(): void
    {
        $now = new DateTimeImmutable('2026-06-05T12:00:00Z', new DateTimeZone('UTC'));
        $reservation = new Reservation(
            id: self::RESERVATION_ID,
            accountId: self::ACCOUNT_ID,
            companyId: self::COMPANY_ID,
            propertyId: self::PROPERTY_ID,
            roomTypeId: self::ROOM_TYPE_ID,
            roomId: self::ROOM_ID,
            ratePlanId: self::RATE_PLAN_ID,
            bookingCode: 'RES-2026-002',
            stayPeriod: StayPeriod::fromDates('2026-06-01', '2026-06-02'),
            status: ReservationStatus::CheckedOut,
            guestContactId: self::GUEST_CONTACT_ID,
            payerCompanyId: null,
            adultsCount: 1,
            childrenCount: 0,
            quotedTotalMinor: 0,
            currency: 'RUB',
            otaChannelCode: 'direct',
            otaExternalId: null,
            createdBy: self::ACTOR_ID,
            createdAt: $now,
            updatedAt: $now,
        );
        $folio = new Folio(
            id: self::FOLIO_ID,
            accountId: self::ACCOUNT_ID,
            companyId: self::COMPANY_ID,
            reservationId: self::RESERVATION_ID,
            folioNumber: 'FOL-EMPTY',
            status: 'closed',
            totalNetMinor: 0,
            totalVatMinor: 0,
            totalGrossMinor: 0,
            paidMinor: 0,
            currency: 'RUB',
            financeOperationId: self::OP_ID,
            closedAt: $now,
            createdAt: $now,
        );

        $this->expectException(DomainProblem::class);
        $this->expectExceptionMessage('zero charges');
        $_mapped = (new HospitalityFinanceDocumentMapper())->mapToFinanceDocumentReadyV1(
            folio: $folio,
            reservation: $reservation,
            charges: [],
            operationId: self::OP_ID,
            idempotencyKey: 'checkout:empty',
            documentDate: $now,
        );
    }
}
