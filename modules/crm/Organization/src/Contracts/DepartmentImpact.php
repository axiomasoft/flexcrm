<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Organization\Contracts;

use FlexCrm\Modules\Organization\Contracts\Data\DepartmentImpactChange;
use FlexCrm\Modules\Organization\Contracts\Data\DepartmentImpactResult;

interface DepartmentImpact
{
    /** Called with the Organization writer's transaction and verified operator still active. */
    #[\NoDiscard]
    public function project(AccessProof $operator, DepartmentImpactChange $serverDelta): DepartmentImpactResult;
}
