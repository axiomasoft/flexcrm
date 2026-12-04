<?php

declare(strict_types=1);

namespace FlexCrm\Verticals\Construction\Domain\Entities;

use DateTimeImmutable;
use FlexCrm\Sdk\Events\Finance\VatRateCode;
use FlexCrm\Verticals\Construction\Domain\ValueObjects\KsDocumentStatus;

final readonly class Ks2Act
{
    public function __construct(
        public string $id,
        public string $accountId,
        public string $companyId,
        public string $siteId,
        public string $estimateId,
        public string $actNumber,
        public int $revisionNo,
        public ?string $supersedesKs2Id,
        public string $accountingDirection,
        public string $counterpartyCompanyId,
        public DateTimeImmutable $periodStart,
        public DateTimeImmutable $periodEnd,
        public DateTimeImmutable $actDate,
        public KsDocumentStatus $status,
        public int $totalNetMinor,
        public VatRateCode $vatRateCode,
        public int $totalVatMinor,
        public int $totalGrossMinor,
        public string $currency,
        public string $edoFormatCode,
        public ?string $edoPackageId,
        public ?string $signedXmlFileId,
        public ?string $pdfFileId,
        public ?string $documentJcsSha256,
        public ?string $financeOperationId,
        public ?DateTimeImmutable $statutoryHoldUntil,
        public string $createdBy,
        public ?string $finalizedBy,
        public ?DateTimeImmutable $finalizedAt,
        public DateTimeImmutable $createdAt,
        public DateTimeImmutable $updatedAt,
    ) {}

    #[\NoDiscard]
    public function finalize(
        string $documentJcsSha256,
        string $financeOperationId,
        ?string $pdfFileId,
        DateTimeImmutable $statutoryHoldUntil,
        string $finalizedBy,
        DateTimeImmutable $finalizedAt,
    ): self {
        return new self(
            id: $this->id,
            accountId: $this->accountId,
            companyId: $this->companyId,
            siteId: $this->siteId,
            estimateId: $this->estimateId,
            actNumber: $this->actNumber,
            revisionNo: $this->revisionNo,
            supersedesKs2Id: $this->supersedesKs2Id,
            accountingDirection: $this->accountingDirection,
            counterpartyCompanyId: $this->counterpartyCompanyId,
            periodStart: $this->periodStart,
            periodEnd: $this->periodEnd,
            actDate: $this->actDate,
            status: KsDocumentStatus::AcceptedFinal,
            totalNetMinor: $this->totalNetMinor,
            vatRateCode: $this->vatRateCode,
            totalVatMinor: $this->totalVatMinor,
            totalGrossMinor: $this->totalGrossMinor,
            currency: $this->currency,
            edoFormatCode: $this->edoFormatCode,
            edoPackageId: $this->edoPackageId,
            signedXmlFileId: $this->signedXmlFileId,
            pdfFileId: $pdfFileId ?? $this->pdfFileId,
            documentJcsSha256: $documentJcsSha256,
            financeOperationId: $financeOperationId,
            statutoryHoldUntil: $statutoryHoldUntil,
            createdBy: $this->createdBy,
            finalizedBy: $finalizedBy,
            finalizedAt: $finalizedAt,
            createdAt: $this->createdAt,
            updatedAt: $finalizedAt,
        );
    }

    #[\NoDiscard]
    public function withEdoDispatchIntent(
        string $operationId,
        string $pendingEdoPackageId,
        DateTimeImmutable $updatedAt,
    ): self {
        return new self(
            id: $this->id,
            accountId: $this->accountId,
            companyId: $this->companyId,
            siteId: $this->siteId,
            estimateId: $this->estimateId,
            actNumber: $this->actNumber,
            revisionNo: $this->revisionNo,
            supersedesKs2Id: $this->supersedesKs2Id,
            accountingDirection: $this->accountingDirection,
            counterpartyCompanyId: $this->counterpartyCompanyId,
            periodStart: $this->periodStart,
            periodEnd: $this->periodEnd,
            actDate: $this->actDate,
            status: $this->status,
            totalNetMinor: $this->totalNetMinor,
            vatRateCode: $this->vatRateCode,
            totalVatMinor: $this->totalVatMinor,
            totalGrossMinor: $this->totalGrossMinor,
            currency: $this->currency,
            edoFormatCode: $this->edoFormatCode,
            edoPackageId: $pendingEdoPackageId,
            signedXmlFileId: $this->signedXmlFileId,
            pdfFileId: $this->pdfFileId,
            documentJcsSha256: $this->documentJcsSha256,
            financeOperationId: $operationId,
            statutoryHoldUntil: $this->statutoryHoldUntil,
            createdBy: $this->createdBy,
            finalizedBy: $this->finalizedBy,
            finalizedAt: $this->finalizedAt,
            createdAt: $this->createdAt,
            updatedAt: $updatedAt,
        );
    }

    #[\NoDiscard]
    public function markEdoDispatched(
        string $edoPackageId,
        ?string $signedXmlFileId,
        DateTimeImmutable $updatedAt,
    ): self {
        $nextStatus = $this->status === KsDocumentStatus::AcceptedFinal
            ? KsDocumentStatus::AcceptedFinal
            : KsDocumentStatus::EdoDispatched;

        return new self(
            id: $this->id,
            accountId: $this->accountId,
            companyId: $this->companyId,
            siteId: $this->siteId,
            estimateId: $this->estimateId,
            actNumber: $this->actNumber,
            revisionNo: $this->revisionNo,
            supersedesKs2Id: $this->supersedesKs2Id,
            accountingDirection: $this->accountingDirection,
            counterpartyCompanyId: $this->counterpartyCompanyId,
            periodStart: $this->periodStart,
            periodEnd: $this->periodEnd,
            actDate: $this->actDate,
            status: $nextStatus,
            totalNetMinor: $this->totalNetMinor,
            vatRateCode: $this->vatRateCode,
            totalVatMinor: $this->totalVatMinor,
            totalGrossMinor: $this->totalGrossMinor,
            currency: $this->currency,
            edoFormatCode: $this->edoFormatCode,
            edoPackageId: $edoPackageId,
            signedXmlFileId: $signedXmlFileId ?? $this->signedXmlFileId,
            pdfFileId: $this->pdfFileId,
            documentJcsSha256: $this->documentJcsSha256,
            financeOperationId: $this->financeOperationId,
            statutoryHoldUntil: $this->statutoryHoldUntil,
            createdBy: $this->createdBy,
            finalizedBy: $this->finalizedBy,
            finalizedAt: $this->finalizedAt,
            createdAt: $this->createdAt,
            updatedAt: $updatedAt,
        );
    }
}
