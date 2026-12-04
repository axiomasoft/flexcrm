<?php

declare(strict_types=1);

namespace FlexCrm\Verticals\Hospitality\Application\Services;

use DateTimeImmutable;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Problem\ProblemCategory;
use FlexCrm\Sdk\Entity\EntityRef;
use FlexCrm\Sdk\Events\Finance\FinanceDocumentKind;
use FlexCrm\Sdk\Events\Finance\FinanceDocumentLineV1;
use FlexCrm\Sdk\Events\Finance\FinanceDocumentReadyV1;
use FlexCrm\Sdk\Events\Finance\VatRateCode;
use FlexCrm\Verticals\Hospitality\Domain\Entities\Folio;
use FlexCrm\Verticals\Hospitality\Domain\Entities\FolioCharge;
use FlexCrm\Verticals\Hospitality\Domain\Entities\Reservation;

/**
 * Maps a closed guest folio (`htl_folios` + `htl_folio_charges`) into a canonical
 * `core.finance.document_ready.v1` (`FinanceDocumentKind::HospitalityFolio`) event payload.
 */
final readonly class HospitalityFinanceDocumentMapper
{
    public const string DEFAULT_INDIVIDUAL_GUEST_INN = '000000000000';

    /**
     * @param list<FolioCharge> $charges
     */
    #[\NoDiscard]
    public function mapToFinanceDocumentReadyV1(
        Folio $folio,
        Reservation $reservation,
        array $charges,
        string $operationId,
        string $idempotencyKey,
        DateTimeImmutable $documentDate,
        string $counterpartyInn = self::DEFAULT_INDIVIDUAL_GUEST_INN,
        ?string $counterpartyKpp = null,
        int $documentRevision = 1,
    ): FinanceDocumentReadyV1 {
        if ($charges === []) {
            throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'hospitality.empty_folio_charges',
                detail: sprintf('Cannot emit finance document for folio "%s" with zero charges.', $folio->folioNumber),
            );
        }

        $lines = [];
        $lineNo = 1;
        $sumNet = 0;
        $sumVat = 0;
        $sumGross = 0;

        foreach ($charges as $charge) {
            $okeiCode = $charge->serviceCode === 'accommodation' ? '876' : '796';
            $vatCode = VatRateCode::from($charge->vatRateCode);

            $lines[] = new FinanceDocumentLineV1(
                lineNo: $lineNo,
                itemCode: $charge->serviceCode,
                description: $charge->description,
                okeiUnitCode: $okeiCode,
                quantityFixed6: $charge->quantityFixed6,
                unitPriceNetMinor: $charge->unitPriceNetMinor,
                netMinor: $charge->netMinor,
                vatRateCode: $vatCode,
                vatMinor: $charge->vatMinor,
                grossMinor: $charge->grossMinor,
            );

            $sumNet += $charge->netMinor;
            $sumVat += $charge->vatMinor;
            $sumGross += $charge->grossMinor;
            ++$lineNo;
        }

        if ($sumNet !== $folio->totalNetMinor || $sumVat !== $folio->totalVatMinor || $sumGross !== $folio->totalGrossMinor) {
            throw new DomainProblem(
                category: ProblemCategory::Conflict,
                errorCode: 'hospitality.folio_totals_mismatch',
                detail: sprintf(
                    'Folio "%s" totals (%d/%d/%d) do not match sum of charge lines (%d/%d/%d).',
                    $folio->folioNumber,
                    $folio->totalNetMinor,
                    $folio->totalVatMinor,
                    $folio->totalGrossMinor,
                    $sumNet,
                    $sumVat,
                    $sumGross,
                ),
            );
        }

        $counterpartyRef = $reservation->payerCompanyId !== null
            ? EntityRef::of('sales.company', $reservation->payerCompanyId)
            : EntityRef::of('sales.contact', $reservation->guestContactId);

        return new FinanceDocumentReadyV1(
            operationId: $operationId,
            idempotencyKey: $idempotencyKey,
            accountId: $folio->accountId,
            companyId: $folio->companyId,
            sourceModuleSlug: 'hospitality',
            sourceEntityRef: EntityRef::of('hospitality.folio', $folio->id),
            documentRevision: $documentRevision,
            supersedesEntityRef: null,
            documentKind: FinanceDocumentKind::HospitalityFolio,
            documentNumber: $folio->folioNumber,
            documentDate: $documentDate,
            accountingDirection: 'receivable_sale',
            counterpartyCompanyRef: $counterpartyRef,
            counterpartyInn: $counterpartyInn,
            counterpartyKpp: $counterpartyKpp,
            currency: $folio->currency,
            totalNetMinor: $sumNet,
            totalVatMinor: $sumVat,
            totalGrossMinor: $sumGross,
            lines: $lines,
            relatedEntityRefs: [
                EntityRef::of('hospitality.reservation', $reservation->id),
            ],
        );
    }
}
