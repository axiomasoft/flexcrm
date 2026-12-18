<?php

declare(strict_types=1);

namespace App\Operations;

use FlexChassis\Kernel\Database\ScopedDatabasePort;
use FlexChassis\Kernel\Identifiers\UuidV7;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Problem\ProblemCategory;
use FlexChassis\Kernel\Scope\ScopeContext;
use FlexChassis\Runtime\Operations\CompiledOperationSpec;
use FlexChassis\Wire\WireError;
use FlexCrm\Modules\Access\Application\Ports\EpochFenceRevalidator;
use FlexCrm\Modules\Access\Contracts\AccessPipeline;
use FlexCrm\Modules\Access\Contracts\FieldPolicyEnforcer;
use FlexCrm\Modules\Access\Contracts\PreparedAuthorization;
use FlexCrm\Modules\Tasks\Application\Actions\TransitionTaskStatusInput;
use FlexCrm\Modules\Tasks\Application\Task\Actions\TransitionTaskAction;
use FlexCrm\Modules\Tasks\Application\Task\Ports\TaskStatusTransitionAdmission;
use FlexCrm\Modules\Tasks\Application\Task\Services\TaskAccess;
use FlexCrm\Modules\Tasks\Domain\Task\TaskRuleViolation;
use FlexCrm\Modules\Tasks\Domain\Task\TaskSnapshot;
use FlexCrm\Modules\Tasks\Domain\Task\TaskTransition;
use FlexCrm\Sdk\Operations\OperationContext;
use Illuminate\Database\ConnectionInterface;
use LogicException;

final class TransitionTaskResource implements OperationResource, TaskStatusTransitionAdmission
{
    private const array OUTPUT_FIELDS = [
        'taskId' => 'id', 'previousStatus' => 'status', 'currentStatus' => 'status',
        'newVersion' => 'version', 'transitionedAtIso8601' => 'updated_at',
    ];

    private ?TaskSnapshot $snapshot = null;
    private ?PreparedAuthorization $actionGrant = null;
    private ?PreparedAuthorization $canonicalGrant = null;
    private ?TaskSnapshot $lockedTask = null;
    private ?string $target = null;
    private ?string $reason = null;
    private ?int $expectedVersion = null;

    public function __construct(
        private readonly ScopedDatabasePort $database,
        private readonly TaskAccess $tasks,
        private readonly TransitionTaskAction $transitions,
        private readonly AccessPipeline $access,
        private readonly EpochFenceRevalidator $fences,
        private readonly FieldPolicyEnforcer $fields,
    ) {}

    public function prepare(CompiledOperationSpec $spec, ScopeContext $scope, array $input): PreparedAuthorization
    {
        $this->snapshot = $this->lockedTask = null;
        $this->canonicalGrant = $this->actionGrant = null;
        if (count($spec->permissions) !== 1 || $spec->permissions[0]['resourceParam'] !== 'taskId'
            || $spec->permissions[0]['entityType'] !== 'tasks.task' || $scope->actorId === null || $scope->scopeId === null) {
            throw new DomainProblem(ProblemCategory::Authorization, 'tasks.active_company_required', 'A task actor and company are required.');
        }
        $id = strtolower(trim($input['taskId']));
        if (!UuidV7::isValid($id)) {
            throw new DomainProblem(ProblemCategory::Validation, 'tasks.invalid_task_id', 'The task ID must be a UUIDv7.');
        }
        try {
            $snapshot = $this->tasks->snapshot($id);
        } catch (WireError $error) {
            if ($error->errorCode !== 'tsk_task_not_found') {
                throw $error;
            }
            throw new DomainProblem(ProblemCategory::NotFound, 'tasks.task_not_found', 'The task was not found.', previous: $error);
        }
        if ($snapshot->companyId !== $scope->scopeId) {
            throw new DomainProblem(ProblemCategory::Authorization, 'access.scope_changed', 'The task company changed.');
        }
        $this->target = $input['targetStatus'];
        $this->expectedVersion = $input['expectedVersion'];
        $this->reason = $input['reason'] ?? null;
        $writes = ['status' => $this->target];
        if (isset($input['reason'])) {
            $writes['reject_reason'] = $input['reason'];
        }
        $canonical = $this->access->prepare($spec->permissions[0]['permissionKey'],
            array_values(array_unique([...self::OUTPUT_FIELDS, ...array_keys($writes)])),
            feature: $spec->entitlements[0]['featureKey'], input: $writes, resource: $this->tasks->resourceFacts($snapshot));
        $action = TaskTransition::between($snapshot->status, $this->target);
        // A replay sees the new version. Only a cache miss needs a still-applicable action-specific grant.
        if ($snapshot->version === $input['expectedVersion'] && $action !== null) {
            try {
                $this->actionGrant = $this->transitions->authorize($snapshot, $scope->actorId, $action, $this->reason);
            } catch (TaskRuleViolation $error) {
                throw new DomainProblem(ProblemCategory::Authorization, 'tasks.transition_denied', $error->getMessage(), previous: $error);
            }
        }
        $this->snapshot = $snapshot;

        return $this->canonicalGrant = $canonical;
    }

    public function revalidate(ConnectionInterface $db, PreparedAuthorization $grant): void
    {
        $this->lockedTask = null;
        if ($grant !== $this->canonicalGrant || $this->snapshot === null || $db !== $this->database->connection()) {
            throw new LogicException('A task transition must use its admitted transaction.');
        }
        if ($this->actionGrant !== null) {
            if ($this->actionGrant->accountId !== $grant->accountId || $this->actionGrant->companyId !== $grant->companyId
                || $this->actionGrant->actorId !== $grant->actorId || $this->actionGrant->activeRoleId !== $grant->activeRoleId
                || $this->actionGrant->principalId !== $grant->principalId || $this->actionGrant->principalType !== $grant->principalType) {
                throw new DomainProblem(ProblemCategory::Authorization, 'access.scope_changed', 'The transition authorization changed.');
            }
            $this->fences->revalidate($this->actionGrant, $db);
        }
        try {
            $this->lockedTask = $this->tasks->lockSnapshot($this->snapshot, requireSameVersion: false);
        } catch (TaskRuleViolation $error) {
            throw new DomainProblem(ProblemCategory::Conflict, 'tasks.version_conflict', $error->getMessage(), previous: $error);
        }
    }

    public function locked(TransitionTaskStatusInput $input, OperationContext $context): array
    {
        $task = $this->lockedTask;
        $grant = $this->canonicalGrant;
        $this->lockedTask = null;
        if ($task === null || $grant === null || !$this->database->isActive() || $task->id !== strtolower(trim($input->taskId))
            || $context->accountId->value !== $grant->accountId || $context->activeCompanyId?->value !== $task->companyId
            || $context->actorUserId->value !== $grant->actorId || $context->activeRoleId?->value !== $grant->activeRoleId
            || $input->targetStatus->value !== $this->target || $input->reason !== $this->reason
            || $input->expectedVersion !== $this->expectedVersion) {
            throw new DomainProblem(ProblemCategory::Authorization, 'tasks.transition_denied', 'The task transition context changed.');
        }
        if ($input->expectedVersion !== $task->version) {
            throw new DomainProblem(ProblemCategory::Conflict, 'tasks.version_conflict', 'The task changed. Refresh and retry.');
        }
        if ($this->actionGrant === null) {
            throw new DomainProblem(ProblemCategory::Conflict, 'tasks.invalid_transition', 'The requested task transition is unavailable.');
        }

        return [$task, $this->actionGrant];
    }

    public function project(PreparedAuthorization $grant, array $payload): array
    {
        $result = [];
        foreach (self::OUTPUT_FIELDS as $key => $path) {
            if (array_key_exists($key, $payload)) {
                $visible = $this->fields->projectRead($grant->fields, [$path => $payload[$key]]);
                if (array_key_exists($path, $visible)) {
                    $result[$key] = $visible[$path];
                }
            }
        }

        return $result;
    }
}
