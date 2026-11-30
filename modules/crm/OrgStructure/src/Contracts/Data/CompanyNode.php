<?php

declare(strict_types=1);

namespace FlexCrm\Modules\OrgStructure\Contracts\Data;

final readonly class CompanyNode
{
    public function __construct(
        public string $id,
        public ?string $parentCompanyId,
        public string $label,
        public string $path,
        public string $kind,
        public string $name,
        public ?string $shortName,
        public ?string $inn,
        public ?string $kpp,
        public ?string $ogrn,
        public bool $isHoldingRoot,
        public bool $isPrimary,
        public string $quotaFreezeStatus,
        public ?string $capacityAllocationRef = null,
    ) {}
}
