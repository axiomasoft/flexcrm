<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Tasks\Domain\Entities;

use DateTimeImmutable;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Problem\ProblemCategory;
use FlexCrm\Modules\Tasks\Domain\Enums\DependencyType;
use FlexCrm\Modules\Tasks\Domain\ValueObjects\LagWorkMinutes;

/**
 * Directed DAG dependency edge (`FS | SS | FF | SF`) with working-minute lag.
 */
final readonly class TaskDependency
{
    public function __construct(
        public string $id,
        public string $companyId,
        public string $predecessorTaskId,
        public string $successorTaskId,
        public DependencyType $dependencyType,
        public LagWorkMinutes $lagWorkMinutes,
        public ?string $projectId = null,
        public ?DateTimeImmutable $createdAt = null,
    ) {
        if (strtolower(trim($predecessorTaskId)) === strtolower(trim($successorTaskId))) {
            throw new DomainProblem(
                category: ProblemCategory::Validation,
                errorCode: 'tasks.dependency_cycle_detected',
                detail: 'Self-referencing task dependency cycle detected.',
                context: ['task_id' => strtolower(trim($predecessorTaskId))],
            );
        }
    }
}
