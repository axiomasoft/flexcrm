<?php

declare(strict_types=1);

namespace FlexCrm\Modules\OrgStructure\Contracts\Data;

final readonly class DepartmentNode
{
    public function __construct(
        public string $id,
        public string $companyId,
        public ?string $parentId,
        public string $label,
        public string $path,
        public string $name,
        public ?string $code,
        public ?string $headUserId,
        public int $sortOrder,
    ) {}
}
