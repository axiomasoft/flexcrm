<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Tasks\Tests\Integration;

use App\Operations\CrmEventSubscriptions;
use App\Operations\OperationReceiptStore;
use FlexChassis\Kernel\Json\JcsCanonicalizer;
use FlexChassis\Kernel\Scope\{ScopeContext, TenantBindingExpectation};
use FlexCrm\Modules\Tasks\Infrastructure\Repositories\RecordTaskResultRepository;
use App\Operations\TaskCreationEvents;
use App\Operations\TransitionTaskResource;
use FlexChassis\Kernel\Database\StateMachineSqlGuard;
use FlexChassis\Kernel\Identifiers\UuidV7;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Runtime\Operations\CompiledOperationSpec;
use FlexCrm\Modules\Access\Application\Ports\EpochFenceRevalidator;
use FlexCrm\Modules\Access\Contracts\PreparedAuthorization;
use FlexCrm\Modules\Access\Contracts\ResolvedFieldPolicy;
use FlexCrm\Modules\Access\Infrastructure\Fls\AntiOracleQueryAstGuard;
use FlexCrm\Modules\Access\Infrastructure\Fls\FieldPolicyEnforcer;
use FlexCrm\Modules\EntityDirectory\Infrastructure\Outbox\EntityLifecycleOutboxPublisher;
use FlexCrm\Modules\Tasks\Application\Actions\TransitionTaskStatusAction;
use FlexCrm\Modules\Tasks\Application\Actions\TransitionTaskStatusInput;
use FlexCrm\Modules\Tasks\Application\Actions\TransitionTaskStatusOutput;
use FlexCrm\Modules\Tasks\Application\Task\Actions\TransitionTaskAction;
use FlexCrm\Modules\Tasks\Domain\Enums\TaskStatus;
use FlexCrm\Modules\Tasks\Domain\Task\TaskTransition;
use FlexCrm\Modules\Tasks\Infrastructure\Persistence\Pg\PgTaskRepository;
use FlexCrm\Modules\Tasks\Infrastructure\StateMachine\TaskStateMachine;
use FlexCrm\Sdk\Operations\OperationContext;
use FlexCrm\Sdk\ValueObjects\UuidV7 as SdkUuid;
use Illuminate\Database\PostgresConnection;
use PHPUnit\Framework\Attributes\Group;

require_once __DIR__.'/TasksCorePostgresTestCase.php';

#[Group('pg-integration')]
final class CanonicalTaskTransitionTest extends TasksCorePostgresTestCase
{
    private TenantBindingExpectation $binding;

    protected function setUp(): void
    {
        parent::setUp();
        $marker = $this->runtime->selectOne('SELECT * FROM public.tenant_binding WHERE singleton');
        self::assertSame('tenant.binding/1', $marker->protocol);
        self::assertSame('tenant-postgres', $marker->owner_id);
        self::assertSame('account:'.$marker->account_id, $marker->resource_ref);
        $this->account = $marker->account_id;
        $this->incarnation = $marker->incarnation;
        $this->binding = new TenantBindingExpectation($marker->resource_ref, $marker->incarnation, $marker->recovery_generation);
    }

    protected function scope(?string $actor = null): ScopeContext
    {
        $scope = parent::scope($actor);
        return new ScopeContext($scope->gucPrefix, $scope->accountId, $scope->incarnation, $scope->scopeId, $scope->scopeMode,
            $scope->visibleScopeIds, $scope->actorId, $scope->activeRoleId, $scope->searchPath, $scope->extensionGucs,
            activeRoleSlug: $scope->activeRoleSlug, scopeGucNoun: $scope->scopeGucNoun, binding: $this->binding);
    }

    public function testTypedSdkAndTaskOperationsUseIdenticalTransitionRulesAndCommitEvents(): void
    {
        $owned = $this->seedTask($this->actor, ['requires_acceptance' => true]);
        $typed = $this->seedTask($this->actor, ['requires_acceptance' => true]);
        [$scoped, , $access, $repository, , $events] = $this->services($this->actor);
        $legacy = new TransitionTaskAction($access, new TaskStateMachine($scoped, new StateMachineSqlGuard(), $repository), $events);
        $version = 1;
        foreach ([TaskTransition::Start, TaskTransition::Pause, TaskTransition::Resume, TaskTransition::Submit,
            TaskTransition::Reject, TaskTransition::Submit, TaskTransition::Accept] as $action) {
            $reason = $action === TaskTransition::Reject ? 'Needs revision' : null;
            $expected = $legacy->execute($owned, $action, $reason, $version);
            $result = $this->sdk($typed, TaskStatus::from($action->target()), $version, $reason);
            self::assertSame($expected['status'], $result->currentStatus);
            self::assertSame($expected['version'], $result->newVersion);
            self::assertSame($typed, $result->taskId);
            $version = $result->newVersion;
        }
        $core = fn (string $task): array => $this->admin->table('integration.events')->where('stream_key', 'tsk:task:'.$task)
            ->where('event_type', 'like', 'tsk.%')->orderBy('stream_seq')->pluck('event_type')->all();
        self::assertSame($core($owned), $core($typed));
        foreach (['tasks.task.status_changed.v1', 'core.entity.updated.v1'] as $kind) {
            $published = $this->admin->table('integration.events')->where('event_type', $kind)->where('account_id', $this->account)
                ->where('scope_id', $this->company)->where('actor_id', $this->actor)->where('active_role_id', $this->roleId)->count();
            self::assertSame(7, $published);
        }
    }

    public function testDirectCompletionAndCancellationPublishTheSameOwnerEvents(): void
    {
        [$scoped, , $access, $repository, , $events] = $this->services($this->actor);
        $legacy = new TransitionTaskAction($access, new TaskStateMachine($scoped, new StateMachineSqlGuard(), $repository), $events);
        foreach ([[TaskTransition::Start, TaskTransition::Complete], [TaskTransition::Cancel]] as $actions) {
            $owned = $this->seedTask($this->actor);
            $typed = $this->seedTask($this->actor);
            $version = 1;
            foreach ($actions as $action) {
                $expected = $legacy->execute($owned, $action, version: $version);
                $changed = $this->sdk($typed, TaskStatus::from($action->target()), $version);
                self::assertSame([$expected['status'], $expected['version']], [$changed->currentStatus, $changed->newVersion]);
                $version = $changed->newVersion;
            }
            $ownerEvents = fn (string $id): array => $this->admin->table('integration.events')->where('stream_key', 'tsk:task:'.$id)
                ->orderBy('stream_seq')->pluck('event_type')->all();
            self::assertSame($ownerEvents($owned), $ownerEvents($typed));
        }
    }

    public function testBothStatusPropertiesUseTheSameReadPolicy(): void
    {
        [$scoped, $access, $taskAccess, $repository, , $events] = $this->services($this->actor);
        $fsm = new TransitionTaskAction($taskAccess, new TaskStateMachine($scoped, new StateMachineSqlGuard(), $repository), $events);
        $resource = new TransitionTaskResource($scoped, $taskAccess, $fsm, $access, $this->createStub(EpochFenceRevalidator::class),
            new FieldPolicyEnforcer(new AntiOracleQueryAstGuard()));
        $grant = $access->prepare('tasks.task.transition', []);
        $payload = ['taskId' => UuidV7::generate(), 'previousStatus' => 'open', 'currentStatus' => 'in_progress'];
        foreach (['hidden', 'masked', 'read_only'] as $mode) {
            $fields = ResolvedFieldPolicy::resolve(['status'], ['fields' => ['status' => ['mode' => $mode, 'mask_strategy' => 'phone_last4']]]);
            $projectedGrant = new PreparedAuthorization(...(['fields' => $fields] + get_object_vars($grant)));
            $visible = $resource->project($projectedGrant, $payload);
            self::assertSame(match ($mode) {
                'hidden' => [],
                'masked' => ['previousStatus' => '***', 'currentStatus' => '***'],
                default => ['previousStatus' => 'open', 'currentStatus' => 'in_progress'],
            }, $visible);
        }
    }

    public function testIncompleteChecklistAndStaleOrInvalidTargetsLeaveNoPartialWrite(): void
    {
        $task = $this->seedTask($this->actor);
        $this->sdk($task, TaskStatus::InProgress, 1);
        $this->tenantTx($this->runtime, fn (PostgresConnection $db) => $db->table('tasks.tsk_checklist_items')->insert([
            'company_id' => $this->company, 'task_id' => $task, 'title' => 'Review', 'is_mandatory' => true,
        ]));
        foreach ([[TaskStatus::Done, 2, 'tasks.dod_incomplete', 422], [TaskStatus::Waiting, 1, 'tasks.version_conflict', 409],
            [TaskStatus::Open, 2, 'tasks.invalid_transition', 409]] as [$status, $version, $code, $http]) {
            try {
                $this->sdk($task, $status, $version);
                self::fail('Expected the task transition to fail.');
            } catch (DomainProblem $error) {
                self::assertSame($code, $error->errorCode);
                self::assertSame($http, $error->httpStatus());
            }
        }
        self::assertSame(2, $this->tenantTx($this->runtime, fn (PostgresConnection $db) => $db->table('tasks.tsk_tasks')->where('id', $task)->value('version')));
        self::assertSame(1, $this->admin->table('integration.events')->where('event_type', 'core.entity.updated.v1')->where('account_id', $this->account)->where('actor_id', $this->actor)->count());
    }

    private function sdk(string $task, TaskStatus $target, int $version, ?string $reason = null): TransitionTaskStatusOutput
    {
        [$scoped, $access, $taskAccess, $repository, , $events] = $this->services($this->actor);
        $transitions = new TransitionTaskAction($taskAccess, new TaskStateMachine($scoped, new StateMachineSqlGuard(), $repository), $events);
        $resource = new TransitionTaskResource($scoped, $taskAccess, $transitions, $access, $this->createStub(EpochFenceRevalidator::class), new FieldPolicyEnforcer(new AntiOracleQueryAstGuard()));
        $action = new TransitionTaskStatusAction($resource, $transitions, PgTaskRepository::checklistRepository($scoped->connection(...)),
            new TaskCreationEvents($scoped, new EntityLifecycleOutboxPublisher($this->runtime), new CrmEventSubscriptions([])),
            new RecordTaskResultRepository($scoped, new OperationReceiptStore(), new JcsCanonicalizer()));
        $ctx = new OperationContext(SdkUuid::fromString($this->account), SdkUuid::fromString($this->company), 'scoped', [$this->company],
            SdkUuid::fromString($this->actor), SdkUuid::fromString($this->roleId), null, ['plan:base'], 1, SdkUuid::fromString(UuidV7::generate()),
            UuidV7::generate(), '00-'.str_repeat('1', 32).'-'.str_repeat('2', 16).'-00', hrtime(true) + 1_000_000_000, 'in_process');
        $spec = new CompiledOperationSpec('tasks.tasks.transition_status', TransitionTaskStatusAction::class, TransitionTaskStatusInput::class,
            TransitionTaskStatusOutput::class, true, 'required_jcs_24h', 'optional_elicitation', true, 600,
            entitlements: [['featureKey' => 'tasks.core.enabled']], permissions: [['permissionKey' => 'tasks.task.transition', 'resourceParam' => 'taskId', 'entityType' => 'tasks.task']]);
        $input = new TransitionTaskStatusInput($task, $target, $version, $reason);
        $grant = $resource->prepare($spec, $this->scope(), ['taskId' => $task, 'targetStatus' => $target->value, 'expectedVersion' => $version, 'reason' => $reason]);

        return $scoped->run(function () use ($resource, $grant, $action, $input, $ctx) {
            $resource->revalidate($this->runtime, $grant);
            return $action->execute($input, $ctx);
        });
    }
}
