<?php

declare(strict_types=1);

namespace FlexCrm\Verticals\Construction\Domain\Contracts;

use FlexCrm\Verticals\Construction\Domain\Entities\SiteContractorAssignment;

interface SiteContractorRepository
{
    #[\NoDiscard]
    public function findActiveAssignment(string $accountId, string $companyId, string $siteId, string $externalUserId): ?SiteContractorAssignment;

    /**
     * Active assignments for one external user inside the active company.
     * `listBySite` already binds `company_id`; this read must too.
     *
     * @return list<SiteContractorAssignment>
     */
    #[\NoDiscard]
    public function listActiveForUser(string $accountId, string $companyId, string $externalUserId): array;

    /**
     * @return list<SiteContractorAssignment>
     */
    #[\NoDiscard]
    public function listBySite(string $accountId, string $companyId, string $siteId): array;

    public function save(SiteContractorAssignment $assignment): void;
}
