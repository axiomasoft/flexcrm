<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Projects\Application\Actions;

final readonly class BindProjectDepartmentOutput
{
    public function __construct(
        public string $projectId,
        public string $deptPath,
        public string $mutation,
        public string $departmentUrn,
        public int $aclEpoch,
    ) {}
}
