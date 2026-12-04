<?php

declare(strict_types=1);

namespace FlexCrm\Verticals\Construction\Domain\Contracts;

use FlexCrm\Verticals\Construction\Domain\Entities\SiteContractorAssignment;

interface SiteContractorRepository
{
    #[\NoDiscard]
    public function findActiveAssignment(string $accountId, string $siteId, string $externalUserId): ?SiteContractorAssignment;

    /**
     * @return list<SiteContractorAssignment>
     */
    #[\NoDiscard]
    public function listActiveForUser(string $accountId, string $externalUserId): array;

    /**
     * @return list<SiteContractorAssignment>
     */
    #[\NoDiscard]
    public function listBySite(string $accountId, string $companyId, string $siteId): array;

    public function save(SiteContractorAssignment $assignment): void;
}
