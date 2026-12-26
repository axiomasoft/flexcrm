<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Commerce\Infrastructure\AiFina;

use Closure;
use DateTimeImmutable;
use FlexChassis\Kernel\Events\EventEnvelope;
use FlexChassis\Kernel\Identifiers\UuidV7;
use FlexChassis\Kernel\Json\JcsCanonicalizer;
use FlexChassis\Kernel\Json\JcsDigest;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Problem\ProblemCategory;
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
     * @param Closure(EventEnvelope): void $outboxWriter
     */
    public function __construct(
        private Closure $outboxWriter,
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
     * Resolves an exact authoritative Commerce invoice snapshot into the v2 draft basis contract (`C44a`, `Z287`).
     */
    #[\NoDiscard]
    public function resolveDraftBasis(
        AuthoritativeInvoiceSnapshotSource $source,
        string $accountId,
        string $companyId,
        ?string $dealId,
        string $installationId,
        string $environment,
        string $tenantOrgId,
        string $externalSystem,
        string $sourceInvoiceId,
        string $settlementPartId,
        int $requestedRevision,
        string $operationId,
        ?string $expectedLeaderMode = null,
        string $targetKind = 'commercial_invoice_draft',
    ): ResolvedDraftBasis {
        return (new CommerceDraftBasisResolver($this->canonicalizer))->resolveExactRevision(
            source: $source,
            accountId: $accountId,
            companyId: $companyId,
            dealId: $dealId,
            installationId: $installationId,
            environment: $environment,
            tenantOrgId: $tenantOrgId,
            externalSystem: $externalSystem,
            sourceInvoiceId: $sourceInvoiceId,
            settlementPartId: $settlementPartId,
            requestedRevision: $requestedRevision,
            operationId: $operationId,
            expectedLeaderMode: $expectedLeaderMode,
            targetKind: $targetKind,
        );
    }

    /**
     * Re-verifies an authoritative Commerce snapshot at confirmation time (`C44a`, `Z287`, `Z291`).
     * Returns only the verified snapshot; changed lines or forged keys fail closed with 409/422.
     */
    #[\NoDiscard]
    public function confirmDraftBasis(
        AuthoritativeInvoiceSnapshotSource $source,
        string $accountId,
        string $companyId,
        ?string $dealId,
        string $installationId,
        string $environment,
        string $tenantOrgId,
        string $externalSystem,
        string $sourceInvoiceId,
        string $settlementPartId,
        int $requestedRevision,
        string $operationId,
        string $expectedBodyDigestSha256,
        ?string $expectedLeaderMode = null,
        ?string $presentedBasisKeySha256 = null,
        ?string $presentedAttemptKey = null,
        ?string $existingAttemptKey = null,
        ?string $existingBodyDigestSha256 = null,
        ?int $existingSnapshotRevision = null,
        string $targetKind = 'commercial_invoice_draft',
    ): ResolvedDraftBasis {
        return (new CommerceDraftBasisResolver($this->canonicalizer))->confirmSnapshot(
            source: $source,
            accountId: $accountId,
            companyId: $companyId,
            dealId: $dealId,
            installationId: $installationId,
            environment: $environment,
            tenantOrgId: $tenantOrgId,
            externalSystem: $externalSystem,
            sourceInvoiceId: $sourceInvoiceId,
            settlementPartId: $settlementPartId,
            requestedRevision: $requestedRevision,
            operationId: $operationId,
            expectedBodyDigestSha256: $expectedBodyDigestSha256,
            expectedLeaderMode: $expectedLeaderMode,
            presentedBasisKeySha256: $presentedBasisKeySha256,
            presentedAttemptKey: $presentedAttemptKey,
            existingAttemptKey: $existingAttemptKey,
            existingBodyDigestSha256: $existingBodyDigestSha256,
            existingSnapshotRevision: $existingSnapshotRevision,
            targetKind: $targetKind,
        );
    }

    /**
     * Resolves an incoming `core.finance.document_ready.v1` event (full or short v1 format)
     * strictly against an authoritative Commerce snapshot (`C44b`, `Z287`, `Z288`).
     */
    #[\NoDiscard]
    public function resolveDraftBasisFromEvent(
        \FlexChassis\Kernel\Events\EventEnvelope $envelope,
        AuthoritativeInvoiceSnapshotSource $source,
        string $accountId,
        string $companyId,
        string $installationId,
        string $environment,
        string $tenantOrgId,
        string $externalSystem,
        string $settlementPartId,
        string $operationId,
        ?string $expectedDealId = null,
        ?string $existingAttemptKey = null,
        string $targetKind = 'commercial_invoice_draft',
    ): EventResolutionResult {
        return (new FinanceDocumentEventAdapter(
            snapshotSource: $source,
            basisResolver: new CommerceDraftBasisResolver($this->canonicalizer),
            canonicalizer: $this->canonicalizer,
        ))->resolveFromEnvelope(
            envelope: $envelope,
            accountId: $accountId,
            companyId: $companyId,
            installationId: $installationId,
            environment: $environment,
            tenantOrgId: $tenantOrgId,
            externalSystem: $externalSystem,
            settlementPartId: $settlementPartId,
            operationId: $operationId,
            expectedDealId: $expectedDealId,
            existingAttemptKey: $existingAttemptKey,
            targetKind: $targetKind,
        );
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

        ($this->outboxWriter)($envelope);

        return $envelope;
    }

    private function mapVatRateCode(int $num, int $den, string $taxCode): VatRateCode
    {
        if ($den <= 0 || $num < 0) {
            throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'commerce.unsupported_vat_rate',
                detail: sprintf('Invalid rational VAT rate %d/%d (taxCode="%s").', $num, $den, $taxCode),
                context: ['numerator' => $num, 'denominator' => $den, 'tax_code' => $taxCode],
                httpStatusOverride: 422,
            );
        }

        $code = strtolower(trim($taxCode));

        if ($num === 0) {
            if (in_array($code, ['vat_exempt_149_2_26', 'exempt_149_2_26', '149_2_26'], true) || str_contains($code, '149')) {
                return VatRateCode::Exempt149_2_26;
            }
            if (in_array($code, ['usn_no_vat', 'no_vat'], true)) {
                return VatRateCode::UsnNoVat;
            }
            if (in_array($code, ['vat_0', '0', 'custom'], true)) {
                return VatRateCode::Vat0;
            }

            throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'commerce.unsupported_vat_rate',
                detail: sprintf('Unsupported zero-rate VAT taxCode "%s" for %d/%d.', $taxCode, $num, $den),
                context: ['numerator' => $num, 'denominator' => $den, 'tax_code' => $taxCode],
                httpStatusOverride: 422,
            );
        }

        $divisor = self::gcd($num, $den);
        $reducedNum = intdiv($num, $divisor);
        $reducedDen = intdiv($den, $divisor);

        return match ([$reducedNum, $reducedDen]) {
            [11, 50], [11, 61] => in_array($code, ['vat_22', 'vat_22_included', 'vat_22_100', 'vat_22_122', 'custom'], true)
                ? VatRateCode::Vat22
                : $this->throwUnsupportedVatRate($num, $den, $taxCode),
            [1, 10], [1, 11] => in_array($code, ['vat_10', 'vat_10_included', 'vat_10_100', 'vat_10_110', 'custom'], true)
                ? VatRateCode::Vat10
                : $this->throwUnsupportedVatRate($num, $den, $taxCode),
            [1, 20], [1, 21] => in_array($code, ['usn_5', 'usn_5_included', 'usn_vat_5', 'vat_5_100', 'vat_5_105', 'custom'], true)
                ? VatRateCode::UsnVat5
                : $this->throwUnsupportedVatRate($num, $den, $taxCode),
            [7, 100], [7, 107] => in_array($code, ['usn_7', 'usn_7_included', 'usn_vat_7', 'vat_7_100', 'vat_7_107', 'custom'], true)
                ? VatRateCode::UsnVat7
                : $this->throwUnsupportedVatRate($num, $den, $taxCode),
            default => $this->throwUnsupportedVatRate($num, $den, $taxCode),
        };
    }

    private function throwUnsupportedVatRate(int $num, int $den, string $taxCode): never
    {
        throw new DomainProblem(
            category: ProblemCategory::Validation,
            errorCode: 'commerce.unsupported_vat_rate',
            detail: sprintf('Unsupported VAT rate %d/%d (taxCode="%s") for iFina finance document export.', $num, $den, $taxCode),
            context: ['numerator' => $num, 'denominator' => $den, 'tax_code' => $taxCode],
            httpStatusOverride: 422,
        );
    }

    private static function gcd(int $a, int $b): int
    {
        $x = abs($a);
        $y = abs($b);
        while ($y !== 0) {
            [$x, $y] = [$y, $x % $y];
        }

        return max(1, $x);
    }
}
