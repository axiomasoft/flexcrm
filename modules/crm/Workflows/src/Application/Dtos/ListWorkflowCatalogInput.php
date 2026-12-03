<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Workflows\Application\Dtos;

final readonly class ListWorkflowCatalogInput
{
    public function __construct(
        public string $catalog,
        public ?string $after = null,
    ) {}
}
