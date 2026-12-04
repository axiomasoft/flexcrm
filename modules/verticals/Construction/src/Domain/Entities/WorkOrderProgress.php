<?php

declare(strict_types=1);

namespace FlexCrm\Verticals\Construction\Domain\Entities;

use DateTimeImmutable;

final readonly class WorkOrderProgress
{
    public const array ACCEPTANCE_STATUSES = ['submitted', 'accepted', 'partially_accepted', 'rejected'];

    /**
     * @param list<string> $evidenceFileIds
     */
    public function __construct(
        public string $id,
        public string $accountId,
        public string $companyId,
        public string $siteId,
        public string $workOrderId,
        public string $estimateItemId,
        public DateTimeImmutable $reportedDate,
        public string $reportedQuantityFixed6,
        public ?string $acceptedQuantityFixed6,
        public string $acceptanceStatus,
        public array $evidenceFileIds,
        public string $submittedBy,
        public ?string $reviewedBy,
        public ?DateTimeImmutable $reviewedAt,
        public ?string $reviewComment,
        public ?string $includedInKs2Id,
        public DateTimeImmutable $createdAt,
    ) {}

    #[\NoDiscard]
    public function review(
        string $acceptanceStatus,
        ?string $acceptedQuantityFixed6,
        string $reviewedBy,
        DateTimeImmutable $reviewedAt,
        ?string $reviewComment,
    ): self {
        return new self(
            id: $this->id,
            accountId: $this->accountId,
            companyId: $this->companyId,
            siteId: $this->siteId,
            workOrderId: $this->workOrderId,
            estimateItemId: $this->estimateItemId,
            reportedDate: $this->reportedDate,
            reportedQuantityFixed6: $this->reportedQuantityFixed6,
            acceptedQuantityFixed6: $acceptedQuantityFixed6,
            acceptanceStatus: $acceptanceStatus,
            evidenceFileIds: $this->evidenceFileIds,
            submittedBy: $this->submittedBy,
            reviewedBy: $reviewedBy,
            reviewedAt: $reviewedAt,
            reviewComment: $reviewComment,
            includedInKs2Id: $this->includedInKs2Id,
            createdAt: $this->createdAt,
        );
    }

    #[\NoDiscard]
    public function linkToKs2(string $ks2ActId): self
    {
        return new self(
            id: $this->id,
            accountId: $this->accountId,
            companyId: $this->companyId,
            siteId: $this->siteId,
            workOrderId: $this->workOrderId,
            estimateItemId: $this->estimateItemId,
            reportedDate: $this->reportedDate,
            reportedQuantityFixed6: $this->reportedQuantityFixed6,
            acceptedQuantityFixed6: $this->acceptedQuantityFixed6,
            acceptanceStatus: $this->acceptanceStatus,
            evidenceFileIds: $this->evidenceFileIds,
            submittedBy: $this->submittedBy,
            reviewedBy: $this->reviewedBy,
            reviewedAt: $this->reviewedAt,
            reviewComment: $this->reviewComment,
            includedInKs2Id: $ks2ActId,
            createdAt: $this->createdAt,
        );
    }
}
