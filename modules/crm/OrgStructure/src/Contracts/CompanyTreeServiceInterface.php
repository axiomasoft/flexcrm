<?php

declare(strict_types=1);

namespace FlexCrm\Modules\OrgStructure\Contracts;

use FlexCrm\Modules\OrgStructure\Contracts\Data\CompanyNode;
use FlexCrm\Modules\OrgStructure\Contracts\Data\OrgActorContext;
use FlexCrm\Modules\OrgStructure\Contracts\Data\TreeMoveResult;

interface CompanyTreeServiceInterface
{
    public function createCompany(
        OrgActorContext $context,
        string $name,
        string $kind,
        ?string $parentCompanyId = null,
        ?string $shortName = null,
        ?string $inn = null,
        ?string $kpp = null,
        ?string $ogrn = null,
        bool $isHoldingRoot = false,
        bool $isPrimary = false,
        ?string $companyId = null,
        ?string $capacityAllocationRef = null,
    ): CompanyNode;

    public function moveSubtree(
        OrgActorContext $context,
        string $companyId,
        ?string $newParentCompanyId,
    ): TreeMoveResult;

    public function archiveCompany(OrgActorContext $context, string $companyId): int;
}
