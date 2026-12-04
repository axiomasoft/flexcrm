<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Commerce\Infrastructure\AiFina;

use Closure;
use DateTimeImmutable;
use FlexChassis\Kernel\Events\EventEnvelope;
use FlexChassis\Kernel\Identifiers\UuidV7;
use FlexChassis\Kernel\Json\JcsCanonicalizer;
use FlexChassis\Kernel\Json\JcsDigest;
use FlexCrm\Modules\Commerce\Domain\Entities\CommercialInvoice;
use FlexCrm\Modules\Commerce\Domain\Entities\QuoteLineItem;
use FlexCrm\Sdk\Entity\EntityRef;
use FlexCrm\Sdk\Events\Finance\FinanceDocumentKind;
use FlexCrm\Sdk\Events\Finance\FinanceDocumentLineV1;
use FlexCrm\Sdk\Events\Finance\FinanceDocumentReadyV1;
use FlexCrm\Sdk\Events\Finance\VatRateCode;

/**
 * Publishes canonical `core.finance.document_ready.v1` events from `crm/Commerce` invoices and UPD 5.03
 * closing documents (`ADR-N22`, `ADR-N24`, `CF-22`, `S02`, `S05`, zero floats, zero imports into `VerticalHost`).
 */
final readonly class CommerceFinanceDocumentBridge
{
    /**
     * @param ?Closure(EventEnvelope): void $outboxWriter
     */
    public function __construct(
        private ?Closure $outboxWriter = null,
        private JcsCanonicalizer $canonicalizer = new JcsCanonicalizer(),
    ) {}

    /**
     * @param non-empty-list<QuoteLineItem> $items
     * @param list<EntityRef> $relatedEntityRefs
     */
    #[\NoDiscard]
    public function mapInvoiceToFinanceDocument(
        string $accountId,
        CommercialInvoice $invoice,
        array $items,
        string $counterpartyCompanyId,
        string $counterpartyInn,
        ?string $counterpartyKpp = null,
        string $operationId = '',
        int $documentRevision = 1,
        ?EntityRef $supersedesEntityRef = null,
        FinanceDocumentKind $documentKind = FinanceDocumentKind::CommercialInvoice,
        array $relatedEntityRefs = [],
        ?string $signedXmlVaultFileRef = null,
    ): FinanceDocumentReadyV1 {
        $resolvedOperationId = $operationId !== '' ? $operationId : UuidV7::generate();
        $sourceRef = EntityRef::of('commerce.invoice', $invoice->id);
        $counterpartyRef = EntityRef::of('sales.company', $counterpartyCompanyId);

        $idempotencyKey = hash('sha256', implode('|', [
            $accountId,
            $invoice->companyId,
            'commerce.invoice:'.$invoice->id,
            (string) $documentRevision,
            $documentKind->value,
        ]));

        $financeLines = [];
        foreach ($items as $item) {
            $financeLines[] = new FinanceDocumentLineV1(
                lineNo: $item->lineNo,
                itemCode: $item->sku !== null && trim($item->sku) !== '' ? $item->sku : $item->productRef,
                description: $item->title,
                okeiUnitCode: '796',
                quantityFixed6: $item->qtyFixed6,
                unitPriceNetMinor: $item->unitMinor,
                netMinor: $item->totals->netMinor,
                vatRateCode: $this->mapVatRateCode($item->vatRate->numerator, $item->vatRate->denominator, $item->vatRate->taxCode),
                vatMinor: $item->totals->vatMinor,
                grossMinor: $item->totals->grossMinor,
            );
        }

        $unsigned = new FinanceDocumentReadyV1(
            operationId: $resolvedOperationId,
            idempotencyKey: $idempotencyKey,
            accountId: $accountId,
            companyId: $invoice->companyId,
            sourceModuleSlug: 'commerce',
            sourceEntityRef: $sourceRef,
            documentRevision: $documentRevision,
            supersedesEntityRef: $supersedesEntityRef,
            documentKind: $documentKind,
            documentNumber: $invoice->invoiceNumber,
            documentDate: DateTimeImmutable::createFromFormat('!Y-m-d', $invoice->shipmentTaxDate) ?: new DateTimeImmutable($invoice->shipmentTaxDate),
            accountingDirection: 'receivable_sale',
            counterpartyCompanyRef: $counterpartyRef,
            counterpartyInn: $counterpartyInn,
            counterpartyKpp: $counterpartyKpp,
            currency: $invoice->currency,
            totalNetMinor: $invoice->totals->netMinor,
            totalVatMinor: $invoice->totals->vatMinor,
            totalGrossMinor: $invoice->totals->grossMinor,
            lines: $financeLines,
            relatedEntityRefs: $relatedEntityRefs,
            signedXmlVaultFileRef: $signedXmlVaultFileRef,
        );

        $docSha256 = hash('sha256', $this->canonicalizer->canonicalizeValue($unsigned->toUnsignedDocumentArray(), true));

        return $unsigned->withDocumentJcsSha256($docSha256);
    }

    /**
     * Builds and writes `core.finance.document_ready.v1` into the transactional Outbox (`S05`).
     */
    #[\NoDiscard]
    public function publishDocumentReady(
        FinanceDocumentReadyV1 $document,
        DateTimeImmutable $occurredAt,
        string $actorId,
        string $activeRoleId,
        string $traceparent = '00-4bf92f3577b34da6a3ce929d0e0e4736-00f067aa0ba902b7-01',
    ): EventEnvelope {
        $payload = $document->toPayloadArray();
        $canonicalJson = $this->canonicalizer->canonicalizeValue($payload, true);
        $digest = JcsDigest::ofCanonical($canonicalJson)->value;

        $envelope = new EventEnvelope(
            eventId: UuidV7::generate(),
            eventType: FinanceDocumentReadyV1::EVENT_TYPE,
            schemaVersion: 1,
            occurredAt: $occurredAt,
            producerCell: 'crm',
            routingScope: 'intra_account',
            accountId: $document->accountId,
            scopeId: $document->companyId,
            originScopeType: 'company',
            originScopeId: $document->companyId,
            actorType: 'human',
            actorId: $actorId,
            activeRoleId: $activeRoleId,
            orderingKey: $document->sourceEntityRef->toUrn(),
            orderingSeq: $document->documentRevision,
            revision: $document->documentRevision,
            payloadSha256: $digest,
            traceparent: $traceparent,
            causationId: $document->operationId,
            correlationId: $document->operationId,
            payload: $payload,
        );

        if ($this->outboxWriter !== null) {
            ($this->outboxWriter)($envelope);
        }

        return $envelope;
    }

    private function mapVatRateCode(int $num, int $den, string $taxCode): VatRateCode
    {
        $lowerCode = strtolower($taxCode);
        if (str_contains($lowerCode, '149')) {
            return VatRateCode::Exempt149_2_26;
        }
        if (str_contains($lowerCode, 'usn_no_vat') || str_contains($lowerCode, 'no_vat')) {
            return VatRateCode::UsnNoVat;
        }
        if ($num === 0) {
            return VatRateCode::Vat0;
        }
        if ($den > 0) {
            $pct = intdiv($num * 100, $den);
            if ($pct === 22) {
                return VatRateCode::Vat22;
            }
            if ($pct === 10) {
                return VatRateCode::Vat10;
            }
            if ($pct === 5) {
                return VatRateCode::UsnVat5;
            }
            if ($pct === 7) {
                return VatRateCode::UsnVat7;
            }
        }

        return VatRateCode::Vat22;
    }
}
