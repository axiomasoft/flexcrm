<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Projects\Domain\Contracts;

use FlexCrm\Modules\Projects\Domain\Entities\ProjectEntityLink;

interface ProjectEntityLinkRepository
{
    /**
     * @return list<ProjectEntityLink>
     */
    #[\NoDiscard]
    public function listByProject(string $projectId): array;

    public function upsertLink(ProjectEntityLink $link): ProjectEntityLink;

    public function removeLink(string $projectId, string $entityType, string $entityId): bool;
}
