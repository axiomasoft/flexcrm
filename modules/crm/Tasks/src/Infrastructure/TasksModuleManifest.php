<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Tasks\Infrastructure;

use Closure;
use DateTimeImmutable;
use FlexChassis\Kernel\Identifiers\UuidV7;
use FlexCrm\Modules\SavedViews\Domain\Contracts\EntityFieldDefinition;
use FlexCrm\Modules\SavedViews\Domain\Contracts\WakeupDispatcher;
use FlexCrm\Modules\SavedViews\Domain\Contracts\WakeupIntent;
use FlexCrm\Modules\SavedViews\Infrastructure\Persistence\InMemoryEntityFieldCatalog;
use FlexCrm\Modules\SavedViews\Infrastructure\SavedViewsModuleManifest;
use FlexCrm\Modules\Tasks\Application\Actions\ConfigureTaskRecurrenceAction;
use FlexCrm\Modules\Tasks\Application\Actions\CreateTaskAction;
use FlexCrm\Modules\Tasks\Application\Actions\CreateTaskTemplateAction;
use FlexCrm\Modules\Tasks\Application\Actions\DeleteTaskAction;
use FlexCrm\Modules\Tasks\Application\Actions\InstantiateTaskTemplateAction;
use FlexCrm\Modules\Tasks\Application\Actions\LinkTaskDependencyAction;
use FlexCrm\Modules\Tasks\Application\Actions\LogTaskTimeEntryAction;
use FlexCrm\Modules\Tasks\Application\Actions\ScheduleWakeupAction;
use FlexCrm\Modules\Tasks\Application\Actions\SpawnTasksFromEventAction;
use FlexCrm\Modules\Tasks\Application\Actions\TransitionTaskStatusAction;
use FlexCrm\Modules\Tasks\Application\Actions\UpdateTaskAction;
use FlexCrm\Modules\Tasks\Application\Actions\UpdateTaskChecklistAction;
use FlexCrm\Modules\Tasks\Application\Queries\GetMemberKpiQuery;
use FlexCrm\Modules\Tasks\Application\Queries\GetTaskCardQuery;
use FlexCrm\Modules\Tasks\Application\Queries\GetTaskDependencyGraphQuery;
use FlexCrm\Modules\Tasks\Application\Queries\SearchTasksQuery;
use FlexCrm\Modules\Tasks\Application\Services\RecurrenceMaterializerService;
use FlexCrm\Modules\Tasks\Application\Services\TaskDagCycleGuardService;
use FlexCrm\Modules\Tasks\Application\Services\WorkdayScheduleMathService;
use FlexCrm\Modules\Tasks\Domain\Contracts\ChecklistRepository;
use FlexCrm\Modules\Tasks\Domain\Contracts\DependencyGraphRepository;
use FlexCrm\Modules\Tasks\Domain\Contracts\KpiCalculator;
use FlexCrm\Modules\Tasks\Domain\Contracts\RecurrenceRepository;
use FlexCrm\Modules\Tasks\Domain\Contracts\SprintRepository;
use FlexCrm\Modules\Tasks\Domain\Contracts\TaskRepository;
use FlexCrm\Modules\Tasks\Domain\Contracts\TaskTemplateRepository;
use FlexCrm\Modules\Tasks\Domain\Contracts\TimeEntryRepository;
use FlexCrm\Modules\Tasks\Domain\Contracts\WakeupScheduler;
use FlexCrm\Modules\Tasks\Domain\Contracts\WorkCalendarReader;
use FlexCrm\Modules\Tasks\Domain\Entities\Checklist;
use FlexCrm\Modules\Tasks\Domain\Entities\ChecklistItem;
use FlexCrm\Modules\Tasks\Domain\Entities\RecurrenceRule;
use FlexCrm\Modules\Tasks\Domain\Entities\Sprint;
use FlexCrm\Modules\Tasks\Domain\Entities\TaskTemplate;
use FlexCrm\Modules\Tasks\Infrastructure\Calendar\CalendarModuleWorkReader;
use FlexCrm\Modules\Tasks\Infrastructure\Panels\TasksSavedViewEntityExecutor;
use FlexCrm\Modules\Tasks\Infrastructure\Persistence\Pg\PgDependencyGraphRepository;
use FlexCrm\Modules\Tasks\Infrastructure\Persistence\Pg\PgKpiCalculator;
use FlexCrm\Modules\Tasks\Infrastructure\Persistence\Pg\PgTaskRepository;
use FlexCrm\Modules\Tasks\Infrastructure\Persistence\Pg\PgTimeEntryRepository;
use FlexCrm\Modules\Tasks\Infrastructure\Providers\WakeupAndViewsServiceProvider;
use FlexCrm\Modules\Tasks\Infrastructure\Recurrence\RlanvinRruleEvaluator;
use FlexCrm\Sdk\Access\PermissionCatalogContributor;
use FlexCrm\Sdk\Access\PermissionDefinition;
use FlexCrm\Sdk\Entity\DiscussionProfile;
use FlexCrm\Sdk\Entity\DriveProfile;
use FlexCrm\Sdk\Entity\EntityRef;
use FlexCrm\Sdk\Entity\EntityTypeContributor;
use FlexCrm\Sdk\Entity\EntityTypeDescriptor;
use FlexCrm\Sdk\Entity\EntityTypeKey;
use FlexCrm\Sdk\Entity\RetentionProfile;
use FlexCrm\Sdk\Events\ConsumerRegistration;
use FlexCrm\Sdk\ModuleManifest;
use FlexCrm\Sdk\Operations\OperationContext;
use FlexCrm\Sdk\ValueObjects\UuidV7 as SdkUuidV7;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\DatabaseManager;
use Illuminate\Support\ServiceProvider;
use stdClass;

/**
 * Declarative `Tasks` module manifest and composition root (`flexcrm/mod-tasks`, schema `tasks.*`,
 * 15 canonical operations / 14 MCP tools, `Calendar` workday math, `rlanvin/php-rrule`, `WakeupDriver`).
 */
final class TasksModuleManifest extends ServiceProvider implements ModuleManifest, PermissionCatalogContributor, EntityTypeContributor
{
    public const string WAKEUP_HANDLERS_TAG = WakeupAndViewsServiceProvider::HANDLERS;

    public function __construct(mixed $app = null)
    {
        if ($app instanceof Application) {
            parent::__construct($app);
        }
    }

    public function register(): void
    {
        $this->app->singleton(self::class, static fn (): self => new self());

        $dbResolver = static fn (Application $c): Closure => static fn (): ConnectionInterface => $c->make(DatabaseManager::class)->connection('tenant');
        $nullableDb = static fn (Application $c): Closure => static fn (): ?ConnectionInterface => $c->bound(DatabaseManager::class)
            ? $c->make(DatabaseManager::class)->connection('tenant')
            : null;

        $this->app->singleton(
            TasksSavedViewEntityExecutor::class,
            static fn (Application $c): TasksSavedViewEntityExecutor => new TasksSavedViewEntityExecutor($dbResolver($c)),
        );
        $this->app->tag([TasksSavedViewEntityExecutor::class], SavedViewsModuleManifest::EXECUTORS_TAG);

        $this->app->singleton(TaskRepository::class, static fn (Application $c): TaskRepository => new PgTaskRepository($dbResolver($c)));
        $this->app->singleton(DependencyGraphRepository::class, static fn (Application $c): DependencyGraphRepository => new PgDependencyGraphRepository($dbResolver($c)));
        $this->app->singleton(TimeEntryRepository::class, static fn (Application $c): TimeEntryRepository => new PgTimeEntryRepository($dbResolver($c)));
        $this->app->singleton(KpiCalculator::class, static fn (Application $c): KpiCalculator => new PgKpiCalculator($dbResolver($c)));
        $this->app->singleton(WorkCalendarReader::class, static fn (Application $c): WorkCalendarReader => new CalendarModuleWorkReader($nullableDb($c)));

        $this->app->singleton(ChecklistRepository::class, static function (Application $c) use ($dbResolver): ChecklistRepository {
            $resolveDb = $dbResolver($c);

            return new class($resolveDb) implements ChecklistRepository {
                /** @param Closure(): ConnectionInterface $db */
                public function __construct(private readonly Closure $db) {}

                public function findByTask(string $companyId, string $taskId): Checklist
                {
                    $rows = ($this->db)()->select(
                        'SELECT * FROM tasks.tsk_checklist_items WHERE company_id = ?::uuid AND task_id = ?::uuid ORDER BY sort_order ASC, id ASC',
                        [$companyId, $taskId],
                    );
                    $items = [];
                    foreach ($rows as $row) {
                        $d = $row instanceof stdClass ? (array) $row : (array) $row;
                        $items[] = new ChecklistItem(
                            id: (string) ($d['id'] ?? ''),
                            companyId: (string) ($d['company_id'] ?? $companyId),
                            taskId: (string) ($d['task_id'] ?? $taskId),
                            title: (string) ($d['title'] ?? ''),
                            isCompleted: (bool) ($d['is_completed'] ?? false),
                            isMandatory: (bool) ($d['is_mandatory'] ?? true),
                            completedByUserId: isset($d['completed_by_user_id']) && is_string($d['completed_by_user_id']) ? $d['completed_by_user_id'] : null,
                            completedAt: isset($d['completed_at']) && is_string($d['completed_at']) ? new DateTimeImmutable($d['completed_at']) : null,
                            sortOrder: (int) ($d['sort_order'] ?? 0),
                        );
                    }

                    return new Checklist($taskId, $companyId, $items);
                }

                public function saveItems(string $companyId, string $taskId, array $items): Checklist
                {
                    $conn = ($this->db)();
                    $conn->statement('DELETE FROM tasks.tsk_checklist_items WHERE company_id = ?::uuid AND task_id = ?::uuid', [$companyId, $taskId]);
                    foreach ($items as $item) {
                        $conn->statement(
                            'INSERT INTO tasks.tsk_checklist_items (id, company_id, task_id, title, is_completed, is_mandatory, completed_by_user_id, completed_at, sort_order)
                             VALUES (?::uuid, ?::uuid, ?::uuid, ?, ?, ?, ?::uuid, ?::timestamptz, ?)',
                            [$item->id, $companyId, $taskId, $item->title, $item->isCompleted, $item->isMandatory, $item->completedByUserId, $item->completedAt?->format(DateTimeImmutable::ATOM), $item->sortOrder],
                        );
                    }

                    return new Checklist($taskId, $companyId, $items);
                }
            };
        });

        $this->app->singleton(SprintRepository::class, static function (Application $c) use ($dbResolver): SprintRepository {
            $resolveDb = $dbResolver($c);

            return new class($resolveDb) implements SprintRepository {
                /** @param Closure(): ConnectionInterface $db */
                public function __construct(private readonly Closure $db) {}

                public function findById(string $companyId, string $sprintId): ?Sprint
                {
                    $row = ($this->db)()->selectOne('SELECT * FROM tasks.tsk_sprints WHERE company_id = ?::uuid AND id = ?::uuid LIMIT 1', [$companyId, $sprintId]);

                    return $row !== null ? self::hydrate($row) : null;
                }

                public function findActiveByProject(string $companyId, string $projectId): ?Sprint
                {
                    $row = ($this->db)()->selectOne("SELECT * FROM tasks.tsk_sprints WHERE company_id = ?::uuid AND project_id = ?::uuid AND status = 'active' LIMIT 1", [$companyId, $projectId]);

                    return $row !== null ? self::hydrate($row) : null;
                }

                private static function hydrate(mixed $row): Sprint
                {
                    $d = $row instanceof stdClass ? (array) $row : (array) $row;

                    return new Sprint(
                        id: (string) ($d['id'] ?? ''),
                        companyId: (string) ($d['company_id'] ?? ''),
                        projectId: (string) ($d['project_id'] ?? ''),
                        name: (string) ($d['name'] ?? ''),
                        status: (string) ($d['status'] ?? 'planned'),
                        startsAt: new DateTimeImmutable((string) ($d['starts_at'] ?? 'now')),
                        endsAt: new DateTimeImmutable((string) ($d['ends_at'] ?? 'now')),
                        goal: isset($d['goal']) && is_string($d['goal']) ? $d['goal'] : null,
                    );
                }
            };
        });

        $this->app->singleton(TaskTemplateRepository::class, static function (Application $c) use ($dbResolver): TaskTemplateRepository {
            $resolveDb = $dbResolver($c);

            return new class($resolveDb) implements TaskTemplateRepository {
                /** @param Closure(): ConnectionInterface $db */
                public function __construct(private readonly Closure $db) {}

                public function findById(string $companyId, string $templateId): ?TaskTemplate
                {
                    $conn = ($this->db)();
                    $row = $conn->selectOne('SELECT * FROM tasks.tsk_templates WHERE company_id = ?::uuid AND id = ?::uuid AND archived_at IS NULL LIMIT 1', [$companyId, $templateId]);
                    if ($row === null) {
                        return null;
                    }
                    $d = $row instanceof stdClass ? (array) $row : (array) $row;
                    $childRows = $conn->select('SELECT * FROM tasks.tsk_template_children WHERE company_id = ?::uuid AND template_id = ?::uuid ORDER BY node_key ASC', [$companyId, $templateId]);
                    $nodes = [];
                    foreach ($childRows as $cRow) {
                        $cd = $cRow instanceof stdClass ? (array) $cRow : (array) $cRow;
                        $nodes[] = [
                            'node_key' => (string) ($cd['node_key'] ?? ''),
                            'title' => (string) ($cd['title'] ?? ''),
                            'parent_node_key' => isset($cd['parent_node_key']) && is_string($cd['parent_node_key']) ? $cd['parent_node_key'] : null,
                            'relative_offset_workdays' => (int) ($cd['relative_start_offset_min'] ?? 0),
                        ];
                    }

                    /** @var array<string, string> $bindings */
                    $bindings = json_decode((string) ($d['role_bindings_json'] ?? '{}'), true) ?: [];
                    /** @var list<array{from: string, to: string, dependency_type?: string, lag_work_minutes?: int}> $edges */
                    $edges = json_decode((string) ($d['dag_edges_json'] ?? '[]'), true) ?: [];

                    return new TaskTemplate(
                        id: (string) ($d['id'] ?? $templateId),
                        companyId: (string) ($d['company_id'] ?? $companyId),
                        title: (string) ($d['title'] ?? ''),
                        authorUserId: (string) ($d['author_id'] ?? ''),
                        nodes: $nodes,
                        roleBindings: $bindings,
                        dagEdges: $edges,
                        recurrenceRrule: isset($d['recurrence_rrule']) && is_string($d['recurrence_rrule']) ? $d['recurrence_rrule'] : null,
                        version: (int) ($d['version'] ?? 1),
                    );
                }

                public function save(TaskTemplate $template): TaskTemplate
                {
                    $conn = ($this->db)();
                    $conn->statement(
                        'INSERT INTO tasks.tsk_templates (id, company_id, title, author_id, role_bindings_json, dag_edges_json, recurrence_rrule, version)
                         VALUES (?::uuid, ?::uuid, ?, ?::uuid, ?::jsonb, ?::jsonb, ?, ?)',
                        [
                            $template->id,
                            $template->companyId,
                            $template->title,
                            $template->authorUserId,
                            json_encode($template->roleBindings === [] ? (object) [] : $template->roleBindings, JSON_THROW_ON_ERROR),
                            json_encode($template->dagEdges, JSON_THROW_ON_ERROR),
                            $template->recurrenceRrule,
                            $template->version,
                        ],
                    );

                    return $template;
                }
            };
        });

        $this->app->singleton(RecurrenceRepository::class, static function (Application $c) use ($dbResolver): RecurrenceRepository {
            $resolveDb = $dbResolver($c);

            return new class($resolveDb) implements RecurrenceRepository {
                /** @param Closure(): ConnectionInterface $db */
                public function __construct(private readonly Closure $db) {}

                public function findById(string $companyId, string $ruleId): ?RecurrenceRule
                {
                    $row = ($this->db)()->selectOne('SELECT * FROM tasks.tsk_recurrence_rules WHERE company_id = ?::uuid AND id = ?::uuid LIMIT 1', [$companyId, $ruleId]);

                    return $row !== null ? self::hydrate($row) : null;
                }

                public function findByTaskId(string $companyId, string $taskId): ?RecurrenceRule
                {
                    $row = ($this->db)()->selectOne('SELECT r.* FROM tasks.tsk_recurrence_rules r JOIN tasks.tsk_tasks t ON t.company_id = r.company_id AND t.recurrence_rule_id = r.id WHERE r.company_id = ?::uuid AND t.id = ?::uuid LIMIT 1', [$companyId, $taskId]);

                    return $row !== null ? self::hydrate($row) : null;
                }

                public function upsertRule(RecurrenceRule $rule): RecurrenceRule
                {
                    ($this->db)()->statement(
                        'INSERT INTO tasks.tsk_recurrence_rules (id, company_id, project_id, task_type_id, template_id, author_id, title, description, rfc5545_rrule, tz_name, wall_time, anchor_local_date, until_local_date, catchup_policy, status, rule_version)
                         VALUES (?::uuid, ?::uuid, ?::uuid, ?::uuid, ?::uuid, ?::uuid, ?, ?, ?, ?, ?::time, ?::date, ?::date, ?, ?, ?)
                         ON CONFLICT (company_id, id) DO UPDATE SET rfc5545_rrule = EXCLUDED.rfc5545_rrule, tz_name = EXCLUDED.tz_name, wall_time = EXCLUDED.wall_time, anchor_local_date = EXCLUDED.anchor_local_date, until_local_date = EXCLUDED.until_local_date, catchup_policy = EXCLUDED.catchup_policy, status = EXCLUDED.status, rule_version = tasks.tsk_recurrence_rules.rule_version + 1',
                        [$rule->id, $rule->companyId, $rule->projectId, $rule->taskTypeId, $rule->templateId, $rule->authorUserId, $rule->title, $rule->description, $rule->rrule, $rule->creatorTimezone, $rule->wallTime, $rule->anchorLocalDate, $rule->untilLocalDate, $rule->catchupPolicy, $rule->status, $rule->version],
                    );

                    return $rule;
                }

                private static function hydrate(mixed $row): RecurrenceRule
                {
                    $d = $row instanceof stdClass ? (array) $row : (array) $row;

                    return new RecurrenceRule(
                        id: (string) ($d['id'] ?? ''),
                        companyId: (string) ($d['company_id'] ?? ''),
                        authorUserId: (string) ($d['author_id'] ?? ''),
                        title: (string) ($d['title'] ?? ''),
                        rrule: (string) ($d['rfc5545_rrule'] ?? ''),
                        creatorTimezone: (string) ($d['tz_name'] ?? 'UTC'),
                        wallTime: (string) ($d['wall_time'] ?? '09:00:00'),
                        anchorLocalDate: (string) ($d['anchor_local_date'] ?? ''),
                        projectId: isset($d['project_id']) && is_string($d['project_id']) ? $d['project_id'] : null,
                        taskTypeId: isset($d['task_type_id']) && is_string($d['task_type_id']) ? $d['task_type_id'] : null,
                        templateId: isset($d['template_id']) && is_string($d['template_id']) ? $d['template_id'] : null,
                        description: isset($d['description']) && is_string($d['description']) ? $d['description'] : null,
                        untilLocalDate: isset($d['until_local_date']) && is_string($d['until_local_date']) ? $d['until_local_date'] : null,
                        materializedUntil: isset($d['materialized_until']) && is_string($d['materialized_until']) ? $d['materialized_until'] : null,
                        catchupPolicy: (string) ($d['catchup_policy'] ?? 'skip_missed'),
                        status: (string) ($d['status'] ?? 'active'),
                        version: (int) ($d['rule_version'] ?? 1),
                    );
                }
            };
        });

        $this->app->singleton(WakeupScheduler::class, static function (Application $c): WakeupScheduler {
            $dispatcher = $c->bound(WakeupDispatcher::class) ? $c->make(WakeupDispatcher::class) : null;

            return new class($dispatcher instanceof WakeupDispatcher ? $dispatcher : null) implements WakeupScheduler {
                public function __construct(private readonly ?WakeupDispatcher $dispatcher) {}

                public function schedule(string $companyId, string $entityType, string $entityId, string $wakeupType, string $dedupeKey, DateTimeImmutable $dueAtUtc, array $payload = [], ?string $correlationId = null): string
                {
                    if ($this->dispatcher === null) {
                        return UuidV7::generate();
                    }
                    $zero = SdkUuidV7::fromString('00000000-0000-7000-8000-000000000000');
                    $companyUuid = SdkUuidV7::fromString($companyId);
                    $ctx = new OperationContext(
                        accountId: $companyUuid,
                        activeCompanyId: $companyUuid,
                        companyMode: 'company',
                        visibleCompanyIds: [$companyUuid->value],
                        actorUserId: $zero,
                        activeRoleId: null,
                        orgScopeLtree: null,
                        licensedAppSlots: ['plan:base'],
                        policyEpoch: 1,
                        operationId: SdkUuidV7::fromString(UuidV7::generate()),
                        idempotencyKey: null,
                        traceparent: '00-aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa-bbbbbbbbbbbbbbbb-01',
                        deadlineMonotonicNs: (int) hrtime(true) + 5_000_000_000,
                        channel: 'in_process',
                    );

                    return $this->dispatcher->dispatch(
                        new WakeupIntent(
                            entity: new EntityRef(EntityTypeKey::fromString($entityType), $entityId),
                            wakeupType: $wakeupType,
                            dedupeKey: $dedupeKey,
                            dueAt: $dueAtUtc,
                            payload: $payload,
                            correlationId: $correlationId,
                        ),
                        $ctx,
                    );
                }

                public function cancel(string $companyId, string $wakeupType, string $dedupeKey): ?string
                {
                    return null;
                }
            };
        });

        $this->app->singleton(RlanvinRruleEvaluator::class);
        $this->app->singleton(TaskDagCycleGuardService::class);
        $this->app->singleton(WorkdayScheduleMathService::class);
        $this->app->singleton(RecurrenceMaterializerService::class);
        $this->app->singleton(SpawnTasksFromEventAction::class);

        foreach ($this->operationClasses() as $operationClass) {
            $this->app->singleton($operationClass);
        }
    }

    public function boot(): void
    {
        if ($this->app->bound(InMemoryEntityFieldCatalog::class)) {
            $catalog = $this->app->make(InMemoryEntityFieldCatalog::class);
            $catalog->registerEntity(
                EntityTypeKey::fromString('tasks.task'),
                'tasks.tsk_tasks',
                [
                    new EntityFieldDefinition('title', 'title', 'text'),
                    new EntityFieldDefinition('status', 'status', 'text'),
                    new EntityFieldDefinition('priority', 'priority', 'bigint'),
                    new EntityFieldDefinition('due_at', 'due_at', 'timestamptz'),
                    new EntityFieldDefinition('assignee_id', 'assignee_id', 'uuid'),
                    new EntityFieldDefinition('author_id', 'author_id', 'uuid'),
                    new EntityFieldDefinition('department_id', 'department_id', 'uuid'),
                    new EntityFieldDefinition('completed_at', 'completed_at', 'timestamptz'),
                ],
            );
        }
    }

    public function moduleSlug(): string
    {
        return 'tasks';
    }

    public function cellId(): string
    {
        return 'crm';
    }

    public function composerPackage(): string
    {
        return 'flexcrm/mod-tasks';
    }

    public function ownedSchemas(): array
    {
        return ['tasks'];
    }

    public function operationClasses(): array
    {
        return [
            SearchTasksQuery::class,
            GetTaskCardQuery::class,
            GetTaskDependencyGraphQuery::class,
            GetMemberKpiQuery::class,
            CreateTaskAction::class,
            UpdateTaskAction::class,
            TransitionTaskStatusAction::class,
            UpdateTaskChecklistAction::class,
            LinkTaskDependencyAction::class,
            CreateTaskTemplateAction::class,
            InstantiateTaskTemplateAction::class,
            ConfigureTaskRecurrenceAction::class,
            LogTaskTimeEntryAction::class,
            ScheduleWakeupAction::class,
            DeleteTaskAction::class,
        ];
    }

    public function eventConsumers(): array
    {
        return [
            new ConsumerRegistration(
                consumerName: 'tasks.deal_won_spawner',
                eventType: 'sales.deal.won.v1',
                handlerClass: SpawnTasksFromEventAction::class,
            ),
            new ConsumerRegistration(
                consumerName: 'tasks.spawn_requested_spawner',
                eventType: 'tasks.spawn_requested.v1',
                handlerClass: SpawnTasksFromEventAction::class,
            ),
        ];
    }

    public function serviceProviderClass(): ?string
    {
        return self::class;
    }

    public function entityTypeContributors(): array
    {
        return [self::class];
    }

    public function permissionCatalogContributors(): array
    {
        return [self::class];
    }

    public function settingsContributors(): array
    {
        return [];
    }

    public function placements(): array
    {
        return [];
    }

    public function permissions(): array
    {
        return [
            new PermissionDefinition('tasks.task.view', 'tasks', 'View tasks', 'Allows searching tasks, reading task cards, and inspecting DAG dependencies.'),
            new PermissionDefinition('tasks.task.create', 'tasks', 'Create tasks', 'Allows creating tasks and instantiating task templates.'),
            new PermissionDefinition('tasks.task.edit', 'tasks', 'Edit tasks', 'Allows updating tasks, checklists, DAG links, and RRULE recurrences.'),
            new PermissionDefinition('tasks.task.transition', 'tasks', 'Transition task status', 'Allows transitioning task lifecycle statuses under StateMachineSqlGuard and DoD checks.'),
            new PermissionDefinition('tasks.task.delete', 'tasks', 'Delete tasks', 'Allows soft-deleting tasks via two-phase ConfirmationGate approval.', sensitive: true),
            new PermissionDefinition('tasks.template.create', 'tasks', 'Create task templates', 'Allows creating reusable task templates with roleBinding and dag_edges.'),
            new PermissionDefinition('tasks.time.log', 'tasks', 'Log task time', 'Allows recording time entries in whole seconds on tasks.'),
            new PermissionDefinition('tasks.kpi.view', 'tasks', 'View task KPI', 'Allows reading member task KPI summaries in integer seconds.'),
            new PermissionDefinition('wire.tasks.schedule_wakeup', 'wire', 'Schedule task wakeups via Wire', 'Internal Wire capability to schedule or cancel delayed task wakeups.', supportedScopes: ['account'], sensitive: true),
        ];
    }

    public function rolePresetGrants(): array
    {
        return [];
    }

    public function entityTypes(): array
    {
        return [
            new EntityTypeDescriptor(
                typeKey: EntityTypeKey::fromString('tasks.task'),
                ownerCell: 'crm',
                qualifiedTable: 'tasks.tsk_tasks',
                displayName: 'Task',
                discussionProfile: new DiscussionProfile(enabled: true),
                driveProfile: new DriveProfile(enabled: true, profileCode: 'task_drive'),
                retentionProfile: new RetentionProfile(supportsLegalHold402Fz: true),
                supportsBoards: true,
                supportsSavedViews: true,
            ),
        ];
    }
}
