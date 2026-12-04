<?php

declare(strict_types=1);

namespace FlexCrm\Verticals\Construction\Domain\Entities;

use DateTimeImmutable;
use FlexCrm\Verticals\Construction\Domain\ValueObjects\ContractorRoleKind;
use FlexCrm\Verticals\Construction\Domain\ValueObjects\SiteWbsPath;

final readonly class SiteContractorAssignment
{
    public const array STATUSES = ['active', 'suspended', 'revoked'];

    public function __construct(
        public string $id,
        public string $accountId,
        public string $companyId,
        public string $siteId,
        public string $contractorCompanyId,
        public string $externalUserId,
        public ContractorRoleKind $contractorRoleKind,
        public ?SiteWbsPath $allowedWbsSubtree,
        public string $status,
        public string $assignedBy,
        public DateTimeImmutable $assignedAt,
        public ?DateTimeImmutable $revokedAt = null,
    ) {}

    #[\NoDiscard]
    public function allowsWbsPath(SiteWbsPath $siteWbs): bool
    {
        if ($this->status !== 'active') {
            return false;
        }

        if ($this->allowedWbsSubtree === null) {
            return true;
        }

        return $siteWbs->isDescendantOf($this->allowedWbsSubtree);
    }
}
