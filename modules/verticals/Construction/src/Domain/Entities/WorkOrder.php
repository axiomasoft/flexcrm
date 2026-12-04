<?php

declare(strict_types=1);

namespace FlexCrm\Verticals\Construction\Domain\Entities;

use DateTimeImmutable;

final readonly class WorkOrder
{
    public const array STATUSES = [
        'draft',
        'issued',
        'in_progress',
        'submitted_for_acceptance',
        'accepted',
        'rejected',
        'closed',
    ];

    public function __construct(
        public string $id,
        public string $accountId,
        public string $companyId,
        public string $siteId,
        public string $estimateId,
        public string $orderNumber,
        public string $title,
        public string $status,
        public ?string $contractorCompanyId,
        public string $assigneeUserId,
        public string $supervisorUserId,
        public DateTimeImmutable $plannedStartDate,
        public DateTimeImmutable $plannedEndDate,
        public int $plannedAmountMinor,
        public DateTimeImmutable $createdAt,
        public DateTimeImmutable $updatedAt,
    ) {}

    #[\NoDiscard]
    public function withStatus(string $status, DateTimeImmutable $updatedAt): self
    {
        return new self(
            id: $this->id,
            accountId: $this->accountId,
            companyId: $this->companyId,
            siteId: $this->siteId,
            estimateId: $this->estimateId,
            orderNumber: $this->orderNumber,
            title: $this->title,
            status: $status,
            contractorCompanyId: $this->contractorCompanyId,
            assigneeUserId: $this->assigneeUserId,
            supervisorUserId: $this->supervisorUserId,
            plannedStartDate: $this->plannedStartDate,
            plannedEndDate: $this->plannedEndDate,
            plannedAmountMinor: $this->plannedAmountMinor,
            createdAt: $this->createdAt,
            updatedAt: $updatedAt,
        );
    }
}
