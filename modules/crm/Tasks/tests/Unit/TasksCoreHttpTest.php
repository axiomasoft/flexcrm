<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Tasks\Tests\Unit;

use Closure;
use FlexChassis\Kernel\Database\ScopedDatabasePort;
use FlexChassis\Kernel\Database\StateMachineSqlGuard;
use FlexChassis\Kernel\Entitlements\LocalEntityCapPort;
use FlexChassis\Kernel\Entitlements\TariffGatePort;
use FlexChassis\Kernel\Scope\SchemaSearchPath;
use FlexChassis\Kernel\Scope\ScopeContext;
use FlexChassis\Kernel\Scope\ScopeMode;
use FlexChassis\Wire\WireError;
use FlexCrm\Modules\Access\Application\Ports\EpochFenceRevalidator;
use FlexCrm\Modules\Access\Application\SixStageAccessPipeline;
use FlexCrm\Modules\Access\Contracts\AccessPipeline;
use FlexCrm\Modules\Access\Contracts\FieldPolicyEnforcer as FieldPolicyEnforcerApi;
use FlexCrm\Modules\Access\Contracts\PreparedAuthorization;
use FlexCrm\Modules\Access\Contracts\ResolvedFieldPolicy;
use FlexCrm\Modules\Access\Infrastructure\Fls\AntiOracleQueryAstGuard;
use FlexCrm\Modules\Access\Infrastructure\Fls\FieldPolicyEnforcer;
use FlexCrm\Modules\Projects\Infrastructure\Providers\ProjectsEndpointCatalog;
use FlexCrm\Modules\Tasks\Application\Dependency\Ports\DependencyRepository;
use FlexCrm\Modules\Tasks\Application\Kpi\Ports\PerformanceRepository;
use FlexCrm\Modules\Tasks\Application\Project\Ports\PlanningRepository;
use FlexCrm\Modules\Tasks\Application\Project\Services\ProjectRecordsAdapter;
use FlexCrm\Modules\Tasks\Application\SavedView\SavedViewVisibility as SavedViewVisibilityApi;
use FlexCrm\Modules\Tasks\Application\Task\Ports\TaskEventPublisher;
use FlexCrm\Modules\Tasks\Application\Task\Ports\TaskRepository;
use FlexCrm\Modules\Tasks\Application\Task\Ports\TaskStateMachine as TaskStateMachineApi;
use FlexCrm\Modules\Tasks\Application\Template\Ports\TaskTemplateRepository;
use FlexCrm\Modules\Tasks\Contracts\ProjectRecords;
use FlexCrm\Modules\Tasks\Contracts\WakeupScheduler;
use FlexCrm\Modules\Tasks\Infrastructure\Providers\TasksEndpointCatalog;
use FlexCrm\Modules\Tasks\Domain\Project\PlanningResource;
use FlexCrm\Modules\Tasks\Domain\SavedView\SavedViewVisibility;
use FlexCrm\Modules\Tasks\Domain\Task\TaskSnapshot;
use FlexCrm\Modules\Tasks\Domain\Task\TaskTransition;
use FlexCrm\Modules\Tasks\Domain\Template\BusinessCalendar;
use FlexCrm\Modules\Tasks\Domain\Template\TaskTemplateTree;
use FlexCrm\Modules\Tasks\Infrastructure\StateMachine\TaskStateMachine;
use Illuminate\Container\Container;
use Illuminate\Database\Connection;
use Illuminate\Foundation\Application;
use Illuminate\Http\Request;
use Illuminate\Routing\Router;
use Illuminate\Support\Facades\Facade;
use Illuminate\Translation\ArrayLoader;
use Illuminate\Translation\Translator;
use Illuminate\Validation\Factory;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Response;

require_once __DIR__.'/bootstrap.php';

#[Group('TasksCore')]
final class TasksCoreHttpTest extends TestCase
{
    private const string ACCOUNT = '018f0000-0000-7000-8000-000000000008';
    private const string ROLE = '018f0000-0000-7000-8000-000000000009';
    private const string COMPANY = '018f0000-0000-7000-8000-000000000001';
    private const string ACTOR = '018f0000-0000-7000-8000-000000000002';
    private const string TASK = '018f0000-0000-7000-8000-000000000003';
    private const string OTHER = '018f0000-0000-7000-8000-000000000004';
    private const string DEPARTMENT = '018f0000-0000-7000-8000-000000000005';
    private const string PROJECT = '018f0000-0000-7000-8000-000000000006';
    private const string STAGE = '018f0000-0000-7000-8000-000000000007';

    private Application $app;
    private ?Container $priorContainer;
    private ?Container $priorFacade;
    private TaskSnapshot $task;
    private array $record = [];
    private ?array $grants = null;
    private bool $licensed = true;
    private string $scope = 'company';

    protected function setUp(): void
    {
        $this->priorContainer = Container::getInstance();
        $this->priorFacade = Facade::getFacadeApplication();
        $this->app = new Application(dirname(__DIR__, 5).'/apps/crm');
        Facade::clearResolvedInstances();
        Facade::setFacadeApplication($this->app);
        $this->app->instance('validator', new Factory(new Translator(new ArrayLoader(), 'en'), $this->app));

        $level = 0;
        $connection = $this->createStub(Connection::class);
        $connection->method('transactionLevel')->willReturnCallback(static function () use (&$level): int {
            return $level;
        });
        $connection->method('selectOne')->willReturn((object) ['previous_token' => '']);
        $builder = $this->createStub(\Illuminate\Database\Query\Builder::class);
        $builder->method('where')->willReturnSelf();
        $builder->method('whereIn')->willReturnSelf();
        $builder->method('lock')->willReturnSelf();
        $builder->method('first')->willReturn(null);
        $builder->method('get')->willReturn(collect([(object) ['id' => self::PROJECT, 'status' => 'active']]));
        $connection->method('table')->willReturn($builder);
        $connection->method('scalar')->willReturnCallback(static fn ($sql, $bindings) => $bindings[0]);
        $this->app->instance(\FlexChassis\Wire\WireProtocol::class, (new \FlexChassis\Wire\Tests\Support\WireFixture())->protocol());
        $this->app->instance(\Illuminate\Database\DatabaseManager::class, $this->createStub(\Illuminate\Database\DatabaseManager::class));
        $db = $this->createStub(ScopedDatabasePort::class);
        $db->method('run')->willReturnCallback(static function (callable $work) use (&$level): mixed {
            ++$level;
            try {
                return $work();
            } finally {
                --$level;
            }
        });
        $db->method('connection')->willReturn($connection);
        $db->method('scope')->willReturn(new ScopeContext(
            'flexcrm', self::ACCOUNT, 'incarnation', self::COMPANY, ScopeMode::Scoped, [self::COMPANY], self::ACTOR, self::ROLE,
            SchemaSearchPath::from(['tasks']), activeRoleSlug: 'owner', scopeGucNoun: 'company',
            binding: new \FlexChassis\Kernel\Scope\TenantBindingExpectation('account:'.self::ACCOUNT, 'incarnation', 'generation'),
        ));
        $db->method('isActive')->willReturnCallback(static fn (): bool => $connection->transactionLevel() > 0);
        $fields = new FieldPolicyEnforcer(new AntiOracleQueryAstGuard());
        $access = new SixStageAccessPipeline(
            static fn (): Connection => $connection,
            $this->authorize(...),
            $fields,
            $db,
            $this->createStub(EpochFenceRevalidator::class),
        );
        $visibility = $this->createStub(SavedViewVisibilityApi::class);
        $visibility->method('resolve')->willReturn(new SavedViewVisibility());
        $tasks = $this->createStub(TaskRepository::class);
        $tasks->method('find')->willReturnCallback(fn (): TaskSnapshot => $this->task);
        $tasks->method('details')->willReturnCallback(fn (): array => $this->record);
        $tasks->method('page')->willReturnCallback(fn (): array => [$this->record]);
        $tasks->method('create')->willReturnCallback(function (string $company, string $actor, array $input): TaskSnapshot {
            $this->record = ['id' => self::TASK] + $input;

            return $this->setTask('open', 1, $input['assignee_id']);
        });
        $tasks->method('update')->willReturnCallback(function (TaskSnapshot $task, array $input): TaskSnapshot {
            $this->record = $input + $this->record;

            return $this->setTask($task->status, $task->version + 1, $task->assigneeId);
        });
        $tasks->method('delete')->willReturnCallback(function (TaskSnapshot $task): int {
            $this->record = [];

            return $task->version + 1;
        });
        $tasks->method('applyTransition')->willReturnCallback(fn (TaskSnapshot $task, TaskTransition $action): int =>
            $this->setTask($action->target(), $task->version + 1, $task->assigneeId)->version);

        $this->app->instance(ScopedDatabasePort::class, $db);
        foreach ([
            AccessPipeline::class => $access,
            FieldPolicyEnforcerApi::class => $fields,
            PlanningRepository::class => $this->createStub(PlanningRepository::class),
            TaskRepository::class => $tasks,
            TaskStateMachineApi::class => new TaskStateMachine($db, new StateMachineSqlGuard(), $tasks),
            TaskEventPublisher::class => $this->createStub(TaskEventPublisher::class),
            PerformanceRepository::class => $this->createStub(PerformanceRepository::class),
            SavedViewVisibilityApi::class => $visibility,
            WakeupScheduler::class => $this->createStub(WakeupScheduler::class),
        ] as $contract => $instance) {
            $this->app->instance($contract, $instance);
        }
        foreach ([
            \FlexCrm\Modules\Tasks\Domain\Contracts\ChecklistRepository::class,
            \FlexCrm\Modules\Projects\Domain\Contracts\ProjectMemberRepository::class,
            \FlexCrm\Modules\Projects\Domain\Contracts\ProjectRepository::class,
            \FlexCrm\Modules\Projects\Domain\Contracts\ProjectWorkspaceProvisioner::class,
        ] as $port) {
            $this->app->instance($port, $this->createStub($port));
        }
        $this->app->make(\FlexCrm\Modules\Tasks\Domain\Contracts\ChecklistRepository::class)
            ->method('findByTask')->willReturn(new \FlexCrm\Modules\Tasks\Domain\Entities\Checklist(self::TASK, self::COMPANY));
        $this->app->instance(\FlexCrm\Modules\Tasks\Application\Actions\ProjectProjectionAction::class,
            new \FlexCrm\Modules\Tasks\Application\Actions\ProjectProjectionAction(
                $db, new \FlexCrm\Modules\Tasks\Infrastructure\Repositories\ProjectProjectionRepository(new StateMachineSqlGuard()),
                static function (Connection $connection, string $company, string $actor, string $project): void {
                    self::assertSame([self::COMPANY, self::ACTOR, self::PROJECT], [$company, $actor, $project]);
                },
            ));
        $this->app->bind(ProjectRecords::class, ProjectRecordsAdapter::class);
        $this->router()->middlewareGroup('api', []);
        $this->router()->aliasMiddleware('throttle', TasksTestThrottle::class);
        TasksEndpointCatalog::registerCore($this->router(), $this->app);
        $this->registerProjectsRoutes();
    }

    protected function tearDown(): void
    {
        Facade::clearResolvedInstances();
        Facade::setFacadeApplication($this->priorFacade);
        Container::setInstance($this->priorContainer);
    }

    public function testHttpLifecycleUsesTheActionGrantAndChecksTheLockedAssignee(): void
    {
        $this->dispatch('POST', '/tasks', ['title' => 'New task'], 201);
        $this->transition('start', 'in_progress', 1);
        $this->transition('pause', 'waiting', 2);
        $this->transition('resume', 'in_progress', 3);

        $this->grants = ['tsk.task.edit'];
        foreach (['submit', 'complete'] as $action) {
            self::assertSame('authorization_denied', $this->dispatch('POST', '/'.self::TASK.'/'.$action, [], 403)['error_code']);
        }
        $this->grants = ['tsk.task.submit'];
        $this->transition('submit', 'review', 4);
        $this->grants = ['tsk.task.accept'];
        $this->transition('accept', 'done', 5);

        $this->setTask('in_progress', 1, self::OTHER);
        $this->grants = ['tsk.task.complete'];
        self::assertSame('tsk_assignee_only', $this->dispatch('POST', '/'.self::TASK.'/complete', [], 403)['error_code']);
        $this->setTask('in_progress', 1, self::ACTOR);
        $this->transition('complete', 'done', 1);
    }

    public function testCustomFieldsRoundTripThroughTheAccessPipeline(): void
    {
        $initial = ['references' => [['code' => 'A', 'private' => 'blocked']]];
        self::assertSame('field_write_forbidden', $this->dispatch('POST', '/tasks', [
            'title' => 'New task', 'custom_data' => $initial,
        ], 403)['error_code']);
        unset($initial['references'][0]['private']);
        $this->dispatch('POST', '/tasks', ['title' => 'New task', 'custom_data' => $initial], 201);
        self::assertSame($initial, $this->dispatch('GET', '/tasks/'.self::TASK)['data']['custom_data']);
        $changed = ['references' => [['code' => 'B'], ['code' => 'C']]];
        $this->dispatch('PATCH', '/tasks/'.self::TASK, ['version' => 1, 'custom_data' => $changed]);
        $this->record['custom_data']['references'][0]['private'] = 'stored before policy changed';
        self::assertSame($changed, $this->dispatch('GET', '/tasks/'.self::TASK)['data']['custom_data']);
        self::assertSame($changed, $this->dispatch('GET', '/tasks')['data'][0]['custom_data']);
    }

    public function testPartialUpdateAndDeleteRespectTheVersionAndGrants(): void
    {
        $path = '/tasks/'.self::TASK;
        $this->dispatch('POST', '/tasks', ['title' => 'Task', 'description' => 'Initial'], 201);
        $this->grants = ['tsk.task.edit'];
        self::assertSame('validation_failed', $this->dispatch('PATCH', $path, ['version' => 1], 422)['error_code']);
        $changed = $this->dispatch('PATCH', $path, ['version' => 1, 'description' => null, 'project_id' => strtoupper(self::PROJECT)]);
        self::assertSame(['data' => ['id' => self::TASK, 'version' => 2]], $changed);
        self::assertSame('Task', $this->record['title']);
        self::assertArrayHasKey('description', $this->record);
        self::assertNull($this->record['description']);
        self::assertSame(self::PROJECT, $this->record['project_id']);
        self::assertSame('authorization_denied', $this->dispatch('DELETE', $path, ['version' => 2], 403)['error_code']);

        $this->grants = ['tsk.task.delete'];
        self::assertSame('stale_version', $this->dispatch('DELETE', $path, ['version' => 1], 409)['error_code']);
        $events = $this->createMock(TaskEventPublisher::class);
        $events->expects(self::once())->method('publish')->with('tsk.task.deleted', self::TASK, 3, []);
        $this->app->instance(TaskEventPublisher::class, $events);
        $this->dispatch('DELETE', $path, ['version' => 2], 204);
        self::assertSame([], $this->record);
    }

    #[Group('TasksAdvanced')]
    public function testV1TemplateCreationAndInstantiationUseTheSavedTreeAndProjectGrants(): void
    {
        TasksEndpointCatalog::registerAdvanced($this->router(), $this->app);
        $nodes = [['node_key' => 'root', 'title' => 'Prepare the invoice', 'relative_due_offset_min' => 15]];
        $tree = new TaskTemplateTree($nodes);
        $template = $this->createMock(TaskTemplateRepository::class);
        $template->expects(self::once())->method('create')->with(self::COMPANY, self::ACTOR, 'Billing', $tree)->willReturn(self::OTHER);
        $template->method('find')->willReturn(['id' => self::OTHER, 'author_id' => self::ACTOR, 'title' => 'Billing', 'version' => 1]);
        $template->method('tree')->willReturn($tree);
        $template->expects(self::once())->method('setTaskStart')->with(self::COMPANY, self::TASK, '2026-12-01T10:00:00+00:00');
        $this->app->instance(TaskTemplateRepository::class, $template);
        $projects = $this->createStub(PlanningRepository::class);
        $projects->method('find')->willReturn(['department_id' => null, 'group_id' => null]);
        $this->app->instance(PlanningRepository::class, $projects);
        foreach ([LocalEntityCapPort::class, DependencyRepository::class, TariffGatePort::class, BusinessCalendar::class] as $port) {
            $this->app->instance($port, $this->createStub($port));
        }

        $this->grants = ['tsk.project.manage'];
        self::assertSame('validation_failed', $this->dispatch('POST', '/templates', ['title' => 'Billing', 'nodes' => [null]], 422)['error_code']);
        self::assertSame(['data' => ['id' => self::OTHER]], $this->dispatch('POST', '/templates', ['title' => 'Billing', 'nodes' => $nodes], 201));
        $path = '/templates/'.self::OTHER.'/instantiate';
        $body = ['project_id' => strtoupper(self::PROJECT), 'anchor_at' => '2026-12-01T10:00:00Z'];
        self::assertSame('validation_failed', $this->dispatch('POST', $path, ['anchor_at' => '2026-02-31T10:00:00Z'] + $body, 422)['error_code']);
        self::assertSame('authorization_denied', $this->dispatch('POST', $path, $body, 403)['error_code']);
        $this->grants[] = 'tsk.task.create';
        self::assertSame(['data' => ['root_task_id' => self::TASK, 'task_ids' => ['root' => self::TASK]]], $this->dispatch('POST', $path, $body, 201));
        self::assertSame(self::PROJECT, $this->record['project_id']);
        self::assertSame('2026-12-01T10:15:00+00:00', $this->record['due_at']);
    }

    public function testCreateAuthorizesEffectiveOwnerDepartmentProjectAndStage(): void
    {
        $this->scope = 'own';
        self::assertSame('authorization_denied', $this->dispatch('POST', '/tasks', [
            'title' => 'New task', 'assignee_id' => self::OTHER,
        ], 403)['error_code']);
        $created = $this->dispatch('POST', '/tasks', ['title' => 'New task', 'description' => null], 201);
        self::assertSame(['data' => ['id' => self::TASK, 'version' => 1]], $created);
        self::assertSame(['id' => self::TASK, 'title' => 'New task', 'description' => null, 'assignee_id' => self::ACTOR], $this->record);
        $this->scope = 'department';
        $this->dispatch('POST', '/tasks', [
            'title' => 'New task', 'assignee_id' => self::OTHER, 'department_id' => self::DEPARTMENT,
            'project_id' => strtoupper(self::PROJECT), 'stage_id' => self::STAGE,
        ], 201);
        self::assertSame('authorization_denied', $this->dispatch('POST', '/tasks', [
            'title' => 'New task', 'department_id' => self::DEPARTMENT, 'project_id' => self::PROJECT, 'stage_id' => self::OTHER,
        ], 403)['error_code']);
    }

    public function testProjectReassignmentChecksBothLocationsAndOwnerlessIsNotOwnScope(): void
    {
        $project = ['id' => self::PROJECT, 'owner_id' => null, 'department_id' => self::DEPARTMENT];
        $repo = $this->createMock(PlanningRepository::class);
        $repo->method('find')->willReturnCallback(static function () use (&$project): array {
            return $project;
        });
        // The projects owner now requires an unconditional company grant even for a local department.
        $repo->expects(self::never())->method('update');
        $this->app->instance(PlanningRepository::class, $repo);
        $this->scope = 'own';
        $this->dispatch('GET', '/projects/'.self::PROJECT, [], 403);
        $project['owner_id'] = self::ACTOR;
        $this->dispatch('PATCH', '/projects/'.self::PROJECT, ['owner_id' => null], 403);
        $this->scope = 'department';
        $this->dispatch('PATCH', '/projects/'.self::PROJECT, ['department_id' => self::OTHER], 403);
        $this->dispatch('PATCH', '/projects/'.self::PROJECT, ['owner_id' => self::OTHER], 403);
    }

    public function testUnlicensedTaskAndPlanningRequestsAreDenied(): void
    {
        $this->licensed = false;
        foreach ([['POST', '/tasks', ['title' => 'New task']], ['GET', '/tasks', []], ['GET', '/projects', []]] as [$method, $path, $input]) {
            self::assertSame('tariff_feature_disabled', $this->dispatch($method, $path, $input, 403)['error_code']);
        }
    }

    private function authorize(
        Connection $db, string $permission, array $fields, ?string $feature, bool $write, ?array $facts,
    ): PreparedAuthorization {
        self::assertSame('tasks.processes.enabled', $feature);
        if (!$this->licensed) {
            throw new WireError('tariff_feature_disabled', 403, 'The feature is disabled.');
        }
        $allowed = match ($this->scope) {
            'own' => ($facts['owner_id'] ?? null) === self::ACTOR,
            'department' => ($facts['department_id'] ?? null) === self::DEPARTMENT
                && ($permission !== 'tsk.task.create'
                    || ($facts['pipeline_id'] === self::PROJECT && $facts['stage'] === self::STAGE)),
            default => true,
        };
        if (!$allowed || ($this->grants !== null && !in_array($permission, $this->grants, true))) {
            throw new WireError('authorization_denied', 403, 'The grant does not cover the operation.');
        }

        return new PreparedAuthorization($db, self::ACCOUNT, self::COMPANY, self::ACTOR, 'user', self::ACTOR, self::ROLE,
            'owner', 'session', 'assignment', 1, 1, 1, 1, 1, 1, $permission,
            ResolvedFieldPolicy::resolve($fields, [
                'default_mode' => 'read_write',
                'explicit_deny' => ['custom_data.references.private'],
            ]), dataScope: $this->scope, companyScopeIds: [self::COMPANY], mutation: $write);
    }

    private function setTask(string $status, int $version, string $assignee): TaskSnapshot
    {
        return $this->task = new TaskSnapshot(self::TASK, self::COMPANY, self::ACTOR, $assignee, $status, false, $version);
    }

    private function transition(string $action, string $status, int $version): void
    {
        $data = $this->dispatch('POST', '/'.self::TASK.'/'.$action, ['version' => $version])['data'];
        self::assertSame(['id' => self::TASK, 'status' => $status, 'version' => $version + 1], $data);
    }

    private function dispatch(string $method, string $path, array $input = [], int $status = 200): array
    {
        $request = Request::create('/api/v1/tasks'.$path, $method, server: ['CONTENT_TYPE' => 'application/json'],
            content: json_encode((object) $input, JSON_THROW_ON_ERROR));
        $proof = $this->createStub(\FlexCrm\Modules\Organization\Contracts\AccessProof::class);
        $proof->method('actorId')->willReturn(self::ACTOR);
        $proof->method('accountId')->willReturn(self::ACCOUNT);
        $proof->method('roleId')->willReturn(self::ROLE);
        $proof->method('companyId')->willReturn(self::COMPANY);
        $proof->method('policyEpoch')->willReturn(1);
        $request->attributes->set(\FlexCrm\Modules\Organization\Contracts\AccessProof::REQUEST_ATTRIBUTE, $proof);
        $this->app->instance('request', $request);
        $response = $this->router()->dispatch($request);
        self::assertSame($status, $response->getStatusCode(), (string) $response->getContent());

        return $status === 204 ? [] : json_decode((string) $response->getContent(), true, flags: JSON_THROW_ON_ERROR);
    }

    private function router(): Router
    {
        return $this->app->make('router');
    }

    private function registerProjectsRoutes(): void
    {
        $readSpecs = [
            ['method' => 'GET', 'path' => 'projects', 'handler' => \FlexCrm\Modules\Projects\Application\Queries\ListTaskProjectsQuery::class, 'input' => \FlexCrm\Modules\Projects\Application\Dtos\ListProjectsInput::class, 'operation_id' => 'projects.project.list', 'envelope_key' => 'data'],
            ['method' => 'GET', 'path' => 'projects/{id}', 'handler' => \FlexCrm\Modules\Projects\Application\Queries\GetTaskProjectQuery::class, 'input' => \FlexCrm\Modules\Projects\Application\Dtos\GetProjectInput::class, 'operation_id' => 'projects.project.get', 'envelope_key' => 'data', 'where_uuid' => ['id']],
        ];
        $writeSpecs = [
            ['method' => 'POST', 'path' => 'projects', 'handler' => \FlexCrm\Modules\Projects\Application\Actions\CreateProjectAction::class, 'input' => \FlexCrm\Modules\Projects\Application\Dtos\CreateProjectInput::class, 'operation_id' => 'projects.project.create', 'success_status' => 201, 'envelope_key' => 'data'],
            ['method' => 'PATCH', 'path' => 'projects/{id}', 'handler' => \FlexCrm\Modules\Projects\Application\Actions\UpdateTaskProjectAction::class, 'input' => \FlexCrm\Modules\Projects\Application\Dtos\UpdateProjectInput::class, 'operation_id' => 'projects.project.update', 'success_status' => 204, 'where_uuid' => ['id']],
            ['method' => 'DELETE', 'path' => 'projects/{id}', 'handler' => \FlexCrm\Modules\Projects\Application\Actions\DeleteProjectAction::class, 'input' => \FlexCrm\Modules\Projects\Application\Dtos\DeleteProjectInput::class, 'operation_id' => 'projects.project.delete', 'success_status' => 204, 'where_uuid' => ['id']],
        ];
        $contextFactory = static function (Request $request): \FlexCrm\Sdk\Operations\OperationContext {
            $key = $request->header('Idempotency-Key');
            $zero = \FlexCrm\Sdk\ValueObjects\UuidV7::fromString('00000000-0000-7000-8000-000000000000');

            return new \FlexCrm\Sdk\Operations\OperationContext(
                accountId: $zero,
                activeCompanyId: $zero,
                companyMode: 'company',
                visibleCompanyIds: [$zero->toString()],
                actorUserId: $zero,
                activeRoleId: null,
                orgScopeLtree: null,
                licensedAppSlots: [],
                policyEpoch: 1,
                operationId: $zero,
                idempotencyKey: is_string($key) && $key !== '' ? $key : null,
                traceparent: (string) $request->header('traceparent', '00-aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa-bbbbbbbbbbbbbbbb-01'),
                deadlineMonotonicNs: (int) hrtime(true) + 5_000_000_000,
                channel: 'rest',
            );
        };
        $app = $this->app;
        $this->router()->prefix('api/v1/tasks')
            ->middleware(['api', \FlexCrm\Modules\Projects\Infrastructure\Http\ProjectsHttpBoundary::class])
            ->group(static function (Router $group) use ($app, $readSpecs, $writeSpecs, $contextFactory): void {
                $group->middleware('throttle:api-read')->group(static function (Router $readGroup) use ($app, $readSpecs, $contextFactory): void {
                    \FlexChassis\Runtime\Http\OperationRouteRegistrar::registerRoutes($readGroup, $app, $readSpecs, $contextFactory);
                });
                $group->middleware('throttle:api-write')->group(static function (Router $writeGroup) use ($app, $writeSpecs, $contextFactory): void {
                    \FlexChassis\Runtime\Http\OperationRouteRegistrar::registerRoutes($writeGroup, $app, $writeSpecs, $contextFactory);
                });
            });
    }
}

final class TasksTestThrottle
{
    public function handle(Request $request, Closure $next): Response
    {
        return $next($request);
    }
}
