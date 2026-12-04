<?php

declare(strict_types=1);

namespace FlexCrm\Verticals\Construction\Domain\Entities;

use DateTimeImmutable;
use FlexCrm\Verticals\Construction\Domain\ValueObjects\SiteWbsPath;

final readonly class ConstructionSite
{
    public const array SITE_KINDS = ['project_site', 'building', 'section', 'floor', 'zone'];
    public const array STATUSES = ['planning', 'active', 'suspended', 'commissioning', 'completed', 'archived'];

    public function __construct(
        public string $id,
        public string $accountId,
        public string $companyId,
        public ?string $parentSiteId,
        public SiteWbsPath $wbsPath,
        public string $code,
        public string $name,
        public string $siteKind,
        public string $status,
        public ?string $addressText,
        public ?string $cadastralNumber,
        public ?string $customerCompanyId,
        public ?string $dealId,
        public ?string $projectSpaceId,
        public int $contractBudgetMinor,
        public int $internalCostCapMinor,
        public string $currency,
        public ?DateTimeImmutable $plannedStartDate,
        public ?DateTimeImmutable $plannedEndDate,
        public string $ownerUserId,
        public ?string $departmentId,
        public ?string $deptPath,
        public DateTimeImmutable $createdAt,
        public DateTimeImmutable $updatedAt,
    ) {}

    #[\NoDiscard]
    public function withWbs(SiteWbsPath $wbsPath, ?string $parentSiteId, DateTimeImmutable $updatedAt): self
    {
        return new self(
            id: $this->id,
            accountId: $this->accountId,
            companyId: $this->companyId,
            parentSiteId: $parentSiteId,
            wbsPath: $wbsPath,
            code: $this->code,
            name: $this->name,
            siteKind: $this->siteKind,
            status: $this->status,
            addressText: $this->addressText,
            cadastralNumber: $this->cadastralNumber,
            customerCompanyId: $this->customerCompanyId,
            dealId: $this->dealId,
            projectSpaceId: $this->projectSpaceId,
            contractBudgetMinor: $this->contractBudgetMinor,
            internalCostCapMinor: $this->internalCostCapMinor,
            currency: $this->currency,
            plannedStartDate: $this->plannedStartDate,
            plannedEndDate: $this->plannedEndDate,
            ownerUserId: $this->ownerUserId,
            departmentId: $this->departmentId,
            deptPath: $this->deptPath,
            createdAt: $this->createdAt,
            updatedAt: $updatedAt,
        );
    }
}
