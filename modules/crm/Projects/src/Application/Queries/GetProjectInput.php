<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Projects\Application\Queries;

use FlexCMS\Sdk\Attributes\FromRoute;

final readonly class GetProjectInput
{
    public function __construct(
        #[FromRoute('projectId')]
        public string $projectId,
    ) {}
}
