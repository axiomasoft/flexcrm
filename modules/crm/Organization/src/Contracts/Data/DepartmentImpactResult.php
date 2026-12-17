<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Organization\Contracts\Data;

final readonly class DepartmentImpactResult
{
    /**
     * @param list<string> $projectIds
     * @param list<string> $unassignedTaskIds
     * @param list<string> $inheritedPermissions
     */
    public function __construct(
        public array $projectIds,
        public array $unassignedTaskIds,
        public array $inheritedPermissions,
        public string $fingerprint,
    ) {}
}
