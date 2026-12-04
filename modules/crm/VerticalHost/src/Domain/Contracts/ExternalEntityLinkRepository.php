<?php

declare(strict_types=1);

namespace FlexCrm\Modules\VerticalHost\Domain\Contracts;

use FlexCrm\Modules\VerticalHost\Domain\Entities\ExternalEntityLink;

interface ExternalEntityLinkRepository
{
    #[\NoDiscard]
    public function upsert(ExternalEntityLink $link): ExternalEntityLink;

    /**
     * @return list<ExternalEntityLink>
     */
    #[\NoDiscard]
    public function findByLocalEntityRef(string $accountId, string $companyId, string $localEntityRef): array;

    /**
     * @param list<string> $visibleCompanyIds
     * @param list<string> $externalEntityRefs Canonical `<type>:<uuid>` references
     * @return array<string, ExternalEntityLink> Keyed by `<type>:<uuid>`
     */
    #[\NoDiscard]
    public function findByExternalEntityRefs(string $accountId, array $visibleCompanyIds, array $externalEntityRefs): array;
}
