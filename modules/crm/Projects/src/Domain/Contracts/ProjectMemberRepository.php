<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Projects\Domain\Contracts;

use FlexCrm\Modules\Projects\Domain\Entities\ProjectMember;

interface ProjectMemberRepository
{
    #[\NoDiscard]
    public function findMember(string $projectId, string $userId): ?ProjectMember;

    /**
     * @return list<ProjectMember>
     */
    #[\NoDiscard]
    public function listByProject(string $projectId): array;

    public function upsertMember(ProjectMember $member): ProjectMember;

    public function removeMember(string $projectId, string $userId): bool;
}
