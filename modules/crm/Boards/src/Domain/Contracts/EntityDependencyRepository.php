<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Boards\Domain\Contracts;

use FlexCrm\Modules\Boards\Domain\Entities\EntityDependency;

interface EntityDependencyRepository
{
    /**
     * Lists all dependency edges within the active/visible company scope for DAG cycle checking.
     *
     * @return list<EntityDependency>
     */
    #[\NoDiscard]
    public function listCompanyGraph(string $companyId): array;

    public function upsertDependency(EntityDependency $dependency): EntityDependency;
}
