<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Projects\Application\Queries;

use FlexCrm\Sdk\Attributes\FromRoute;

final readonly class GetProjectInput
{
    /**
     * @param list<string> $assignedOrFollowedEntityKeys
     */
    public function __construct(
        #[FromRoute('projectId')]
        public string $projectId,
        public array $assignedOrFollowedEntityKeys = [],
    ) {}
}
