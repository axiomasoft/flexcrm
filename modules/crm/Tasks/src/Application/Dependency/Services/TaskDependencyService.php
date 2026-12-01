<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Tasks\Application\Dependency\Services;

use Closure;
use FlexCrm\Modules\AccessControl\Contracts\AccessPipelinePort;
use FlexCrm\Modules\AccessControl\Contracts\PreparedAuthorization;
use FlexCrm\Modules\Tasks\Application\Dependency\Ports\DependencyRepository;
use FlexCrm\Modules\Tasks\Application\Task\Services\TaskAccess;
use FlexCrm\Modules\Tasks\Domain\Task\TaskRuleViolation;
use FlexCrm\Modules\Tasks\Domain\Task\TaskSnapshot;
use RuntimeException;

final readonly class TaskDependencyService
{
    public const string FEATURE = 'tasks.recurrence_dependencies_kpi';
    public const string PERMISSION = 'tsk.task.edit';

    public function __construct(
        private AccessPipelinePort $access,
        private TaskAccess $tasks,
        private DependencyRepository $dependencies,
    ) {}

    /** @return array{TaskSnapshot, TaskSnapshot} */
    public function endpoints(string $predecessorId, string $successorId): array
    {
        if ($predecessorId === $successorId) {
            throw self::cycle();
        }

        try {
            $predecessor = $this->tasks->snapshot($predecessorId);
            $successor = $this->tasks->snapshot($successorId);
        } catch (RuntimeException $error) {
            if ((get_object_vars($error)['errorCode'] ?? null) !== 'tsk_task_not_found') {
                throw $error;
            }
            throw self::differentProject();
        }

        if ($predecessor->companyId !== $successor->companyId || $predecessor->projectId === null
            || $predecessor->projectId !== $successor->projectId) {
            throw self::differentProject();
        }

        return [$predecessor, $successor];
    }

    /**
     * @template T
     * @param Closure(TaskSnapshot, TaskSnapshot, string, ?string): T $write
     * @param (Closure(PreparedAuthorization): ?string)|null $limitFor
     * @param array<string, mixed> $input
     * @return T
     */
    public function mutate(
        TaskSnapshot $predecessor,
        TaskSnapshot $successor,
        Closure $write,
        ?Closure $limitFor = null,
        array $input = [],
    ): mixed {
        $first = $this->access->prepare(
            self::PERMISSION, array_keys($input), feature: self::FEATURE, input: $input, resource: $predecessor->accessFacts(),
        );
        $second = $this->access->prepare(self::PERMISSION, [], feature: self::FEATURE, input: [], resource: $successor->accessFacts());
        $limit = $limitFor === null ? null : $limitFor($first);
        $project = $predecessor->projectId ?? throw self::differentProject();

        return $this->access->execute($first, fn (): mixed => $this->access->execute($second, function () use (
            $predecessor, $successor, $project, $write, $limit,
        ): mixed {
            $this->dependencies->lockCompanyGraph($predecessor->companyId);
            $ordered = [$predecessor->id => $predecessor, $successor->id => $successor];
            ksort($ordered);
            foreach ($ordered as $task) {
                $this->tasks->lockSnapshot($task);
            }

            return $write($predecessor, $successor, $project, $limit);
        }));
    }

    public static function cycle(): TaskRuleViolation
    {
        return TaskRuleViolation::invalidInput('The dependency would create a cycle.', 'tsk_dependency_cycle_detected');
    }

    private static function differentProject(): TaskRuleViolation
    {
        return TaskRuleViolation::invalidInput('Both tasks must belong to the same company and project.', 'tsk_dependency_project_mismatch');
    }
}
