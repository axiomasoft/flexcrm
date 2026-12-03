<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Workflows\Application\Dtos;

final readonly class GetWorkflowCatalogItemInput
{
    public function __construct(
        public string $catalog,
        public string $id,
    ) {}
}
