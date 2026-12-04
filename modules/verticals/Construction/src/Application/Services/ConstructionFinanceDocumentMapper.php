<?php

declare(strict_types=1);

namespace FlexCrm\Verticals\Construction\Application\Services;

use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Problem\ProblemCategory;
use FlexCrm\Sdk\Entity\EntityRef;
use FlexCrm\Sdk\Events\Finance\FinanceDocumentKind;
use FlexCrm\Sdk\Events\Finance\FinanceDocumentLineV1;
use FlexCrm\Sdk\Events\Finance\FinanceDocumentReadyV1;
use FlexCrm\Verticals\Construction\Domain\Entities\Ks2Act;
use FlexCrm\Verticals\Construction\Domain\Entities\Ks2Line;

/**
 * Pure mapper translating finalized `Ks2Act` + `Ks2Line[]` into canonical `FinanceDocumentReadyV1`
 * for `FinanceDocumentOutboxBridge` (`core.finance.document_ready.v1`, strictly zero float).
 */
final readonly class ConstructionFinanceDocumentMapper
{
    /**
     * @param list<Ks2Line> $lines
     * @param list<EntityRef> $relatedEntityRefs
     */
    #[\NoDiscard]
    public function mapKs2Act(
        Ks2Act $act,
        array $lines,
        string $operationId,
        string $idempotencyKey,
        string $counterpartyInn,
        ?string $counterpartyKpp = null,
        ?string $signedXmlVaultFileRef = null,
        array $relatedEntityRefs = [],
    ): FinanceDocumentReadyV1 {
        if ($lines === []) {
            throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'construction.ks2_empty_lines',
                detail: sprintf('KS-2 act "%s" cannot produce FinanceDocumentReadyV1 without lines.', $act->id),
            );
        }

        $siteRef = EntityRef::of('construction.site', $act->siteId);
        $estimateRef = EntityRef::of('construction.estimate', $act->estimateId);
        $allRelated = [$siteRef, $estimateRef, ...$relatedEntityRefs];

        $mappedLines = [];
        foreach ($lines as $line) {
            $mappedLines[] = new FinanceDocumentLineV1(
                lineNo: $line->lineNo,
                itemCode: $line->normativeCode,
                description: $line->workName,
                okeiUnitCode: $line->okeiUnitCode,
                quantityFixed6: $line->quantityFixed6,
                unitPriceNetMinor: $line->unitPriceNetMinor,
                netMinor: $line->lineNetMinor,
                vatRateCode: $act->vatRateCode,
                vatMinor: $line->lineVatMinor,
                grossMinor: $line->lineGrossMinor,
                costCenterCode: $act->siteId,
                analyticProjectRef: $siteRef->toUrn(),
            );
        }

        return new FinanceDocumentReadyV1(
            operationId: $operationId,
            idempotencyKey: $idempotencyKey,
            accountId: $act->accountId,
            companyId: $act->companyId,
            sourceModuleSlug: 'construction',
            sourceEntityRef: EntityRef::of('construction.ks2_act', $act->id),
            documentRevision: $act->revisionNo,
            supersedesEntityRef: $act->supersedesKs2Id !== null
                ? EntityRef::of('construction.ks2_act', $act->supersedesKs2Id)
                : null,
            documentKind: FinanceDocumentKind::Ks2Act,
            documentNumber: $act->actNumber,
            documentDate: $act->actDate,
            accountingDirection: $act->accountingDirection,
            counterpartyCompanyRef: EntityRef::of('sales.company', $act->counterpartyCompanyId),
            counterpartyInn: $counterpartyInn,
            counterpartyKpp: $counterpartyKpp,
            currency: $act->currency,
            totalNetMinor: $act->totalNetMinor,
            totalVatMinor: $act->totalVatMinor,
            totalGrossMinor: $act->totalGrossMinor,
            lines: $mappedLines,
            relatedEntityRefs: $allRelated,
            signedXmlVaultFileRef: $signedXmlVaultFileRef,
            documentJcsSha256: $act->documentJcsSha256,
        );
    }
}
