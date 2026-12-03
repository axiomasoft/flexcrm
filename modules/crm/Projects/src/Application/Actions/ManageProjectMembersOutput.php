<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Projects\Application\Actions;

final readonly class ManageProjectMembersOutput
{
    public function __construct(
        public string $projectId,
        public string $userId,
        public string $mutation,
        public string $principalUrn,
        public int $aclEpoch,
    ) {}
}
