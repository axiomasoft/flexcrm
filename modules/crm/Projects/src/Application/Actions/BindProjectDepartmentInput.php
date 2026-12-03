<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Projects\Application\Actions;

use FlexCrm\Sdk\Attributes\FromRoute;

final readonly class BindProjectDepartmentInput
{
    public function __construct(
        #[FromRoute('projectId')]
        public string $projectId,
        public string $mutation,
        public string $deptPath,
        public bool $includeSubdepartments = true,
        public string $defaultProjectRole = 'project_member',
    ) {}
}
