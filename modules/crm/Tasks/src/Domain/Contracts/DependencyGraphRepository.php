<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Tasks\Domain\Contracts;

use FlexCrm\Modules\Tasks\Domain\Entities\TaskDependency;

/**
 * Pure role contract for `FS | SS | FF | SF` task DAG edges (`WITH RECURSIVE ... CYCLE`).
 */
interface DependencyGraphRepository
{
    /**
     * @return list<TaskDependency>
     */
    #[\NoDiscard]
    public function listByTask(string $companyId, string $taskId): array;

    /**
     * @return list<TaskDependency>
     */
    #[\NoDiscard]
    public function listByCompany(string $companyId): array;

    #[\NoDiscard]
    public function wouldCreateCycle(string $companyId, string $predecessorTaskId, string $successorTaskId): bool;

    #[\NoDiscard]
    public function upsertDependency(TaskDependency $dependency): TaskDependency;
}
