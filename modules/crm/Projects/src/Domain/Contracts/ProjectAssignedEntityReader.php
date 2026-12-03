<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Projects\Domain\Contracts;

use FlexCrm\Modules\Projects\Domain\Entities\Project;
use FlexCrm\Modules\Projects\Domain\Entities\ProjectEntityLink;
use FlexCrm\Sdk\Operations\OperationContext;

/**
 * Resolves `<entityType>:<lowercaseEntityId>` keys assigned to or followed by the active actor
 * server-side (`S11`). Implementations MUST fail closed (`[]`) when assignment state is unavailable.
 */
interface ProjectAssignedEntityReader
{
    /**
     * @param list<ProjectEntityLink> $links
     * @return list<string>
     */
    #[\NoDiscard]
    public function listAssignedOrFollowedEntityKeys(
        Project $project,
        OperationContext $ctx,
        array $links,
    ): array;
}
