<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Tasks\Application\Task\Services;

use Closure;
use FlexChassis\Kernel\Database\ScopedDatabasePort;
use FlexCrm\Modules\Access\Contracts\AccessPipeline;
use FlexCrm\Modules\Access\Contracts\PreparedAuthorization;
use FlexCrm\Modules\Tasks\Application\SavedView\SavedViewVisibility;
use FlexCrm\Modules\Tasks\Application\Task\Ports\TaskRepository;
use FlexCrm\Modules\Tasks\Domain\SavedView\SavedViewTarget;
use FlexCrm\Modules\Tasks\Domain\Task\TaskRuleViolation;
use FlexCrm\Modules\Tasks\Domain\Task\TaskSnapshot;
use RuntimeException;

final readonly class TaskAccess
{
    public const string FEATURE = 'tasks.processes.enabled';

    public function __construct(
        private ScopedDatabasePort $db,
        private AccessPipeline $access,
        private TaskRepository $tasks,
        private ?SavedViewVisibility $visibility = null,
    ) {}

    public function actor(): string
    {
        $resolve = fn (): string => $this->db->scope()->actorId
            ?? throw TaskRuleViolation::denied('authorization_denied', 'A task actor is required.');

        return $this->db->isActive() ? $resolve() : $this->db->run($resolve);
    }

    public function snapshot(string $id): TaskSnapshot
    {
        return $this->db->run(function () use ($id): TaskSnapshot {
            $company = $this->db->scope()->scopeId
                ?? throw TaskRuleViolation::denied('authorization_denied', 'A company scope is required.');

            return $this->tasks->find($company, $id);
        });
    }

    /** @param array<string, mixed> $destination */
    public function authorize(
        TaskSnapshot $task, string $permission, ?array $input = [], array $fields = [],
        bool $asAuthor = false, array $destination = [],
    ): PreparedAuthorization {
        $facts = $destination + $this->resourceFacts($task);
        if ($asAuthor && $this->actor() === $task->authorId) {
            $facts['owner_id'] = $task->authorId;
        }
        try {
            return $this->access->prepare($permission, $fields, feature: self::FEATURE, input: $input, resource: $facts);
        } catch (TaskRuleViolation|RuntimeException $error) {
            if ($permission !== 'tsk.task.view' || $input !== null || $task->groupId === null
                || $this->visibility === null || !self::isAuthorizationDenied($error)) {
                throw $error;
            }
            $collection = $this->access->prepare($permission, [], feature: self::FEATURE, collection: true);
            $visible = $this->visibility->resolve($collection, SavedViewTarget::Task);
            if (!in_array($task->groupId, $visible->memberGroupIds, true)) {
                throw $error;
            }
            $facts['group_member_ids'] = [$collection->actorId];

            return $this->access->prepare($permission, $fields, feature: self::FEATURE, resource: $facts);
        }
    }

    public function authorizeReview(TaskSnapshot $task, string $actor): PreparedAuthorization
    {
        try {
            return $this->authorize($task, 'tsk.task.accept');
        } catch (TaskRuleViolation|RuntimeException $error) {
            if ($actor !== $task->authorId || !self::isAuthorizationDenied($error)) {
                throw $error;
            }

            return $this->authorize($task, 'tsk.task.edit', asAuthor: true);
        }
    }

    /**
     * @template T
     * @param Closure(TaskSnapshot): T $work
     * @return T
     */
    public function withLockedTask(TaskSnapshot $snapshot, PreparedAuthorization $grant, Closure $work): mixed
    {
        $execute = function () use ($snapshot, $work): mixed {
            return $work($this->lockSnapshot($snapshot));
        };

        return $this->access->execute($grant, $execute);
    }

    public function lockSnapshot(TaskSnapshot $snapshot, bool $requireSameVersion = true): TaskSnapshot
    {
        $task = $this->tasks->find($snapshot->companyId, $snapshot->id, lock: true);
        if (($requireSameVersion && $task->version !== $snapshot->version) || $this->resourceFacts($task) !== $this->resourceFacts($snapshot)) {
            throw TaskRuleViolation::conflict('stale_version', 'The task changed. Refresh and retry.');
        }

        return $task;
    }

    private static function isAuthorizationDenied(TaskRuleViolation|RuntimeException $error): bool
    {
        if ($error instanceof TaskRuleViolation) {
            return $error->errorCode === 'authorization_denied';
        }

        return (get_object_vars($error)['errorCode'] ?? null) === 'authorization_denied';
    }

    /** @return array<string, mixed> */
    public function resourceFacts(TaskSnapshot $task): array
    {
        $actor = $this->actor();

        return ['coassignee_ids' => in_array($actor, $task->coassigneeIds, true) ? [$actor] : []] + $task->accessFacts();
    }
}
