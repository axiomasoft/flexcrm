<?php

declare(strict_types=1);

namespace FlexCrm\Verticals\Construction\Domain\Contracts;

use FlexCrm\Verticals\Construction\Domain\Entities\ConstructionSite;

interface SiteRepository
{
    #[\NoDiscard]
    public function findById(string $accountId, string $companyId, string $siteId, bool $forUpdate = false): ?ConstructionSite;

    /**
     * @return list<ConstructionSite>
     */
    #[\NoDiscard]
    public function listForCompany(string $accountId, string $companyId, ?string $status = null): array;

    /**
     * Lists sites matching an explicit set of assigned site IDs (used for `DataScope::AssignedObject`).
     * The company predicate matches `findById` and `listForCompany`; assigned ids alone are not a company proof.
     *
     * @param list<string> $siteIds
     * @return list<ConstructionSite>
     */
    #[\NoDiscard]
    public function listByIds(string $accountId, string $companyId, array $siteIds, ?string $status = null): array;

    public function save(ConstructionSite $site): void;
}
