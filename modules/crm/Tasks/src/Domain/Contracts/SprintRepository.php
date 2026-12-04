<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Tasks\Domain\Contracts;

use FlexCrm\Modules\Tasks\Domain\Entities\Sprint;

/**
 * Pure role contract for reading project sprints (`tasks.tsk_sprints`).
 */
interface SprintRepository
{
    #[\NoDiscard]
    public function findById(string $companyId, string $sprintId): ?Sprint;

    #[\NoDiscard]
    public function findActiveByProject(string $companyId, string $projectId): ?Sprint;
}
