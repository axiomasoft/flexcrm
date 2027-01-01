<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Tasks\Infrastructure;

use Flex\Kernel\Database\ScopedDatabasePort;
use Flex\Wire\Client\CurlWireTransport;
use Flex\Wire\Client\WireClient;
use Flex\Wire\WireProtocol;
use FlexCrm\Modules\Projects\Infrastructure\Repositories\ProjectWorkspaceRepository;
use FlexCrm\Modules\Tasks\Application\Actions\CreateTaskFromSourceAction;
use FlexCrm\Modules\Tasks\Infrastructure\Repositories\CreateTaskFromSourceRepository;
use Illuminate\Database\Connection;
use Illuminate\Database\DatabaseManager;
use FlexCrm\Modules\Tasks\Application\Actions\ProjectProjectionAction;
use FlexCrm\Modules\Tasks\Infrastructure\Repositories\ProjectProjectionRepository;
use FlexCrm\Modules\Tasks\Application\Actions\{ApplyTaskScheduleAction, ConfigureTaskRecurrenceAction, CreateTaskAction, CreateTaskTemplateAction, DeleteTaskAction, InstantiateTaskTemplateAction, LinkTaskDependencyAction, LogTaskTimeEntryAction, PreviewTaskScheduleAction, ReadTaskScheduleWindowAction, ScheduleWakeupAction, SpawnTasksFromEventAction, TransitionTaskStatusAction, UpdateTaskAction, UpdateTaskChecklistAction};
use FlexCrm\Modules\Tasks\Application\Queries\{GetMemberKpiQuery, GetTaskCardQuery, GetTaskDependencyGraphQuery, ReadTaskCalendarWindowQuery, SearchTasksQuery};
use FlexCrm\Modules\Tasks\Infrastructure\Persistence\Pg\PgTaskRepository;
use FlexCrm\Modules\Tasks\Infrastructure\Persistence\TaskTable;
use Flex\Sdk\Access\{PermissionCatalogContributor, PermissionDefinition, RolePresetGrant};
use Flex\Sdk\Entity\{EntityTypeContributor, EntityTypeDescriptor, EntityTypeKey, RetentionProfile};
use FlexCrm\Sdk\Entity\{DiscussionProfile, DriveProfile};
use Flex\Sdk\Events\ConsumerRegistration;
use FlexCrm\Sdk\CellModuleManifest;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Support\ServiceProvider;

final class TasksModuleManifest extends ServiceProvider implements CellModuleManifest, PermissionCatalogContributor, EntityTypeContributor
{
    public function __construct(mixed $app = null) { if ($app instanceof Application) { parent::__construct($app); } }
    public function register(): void
    {
        PgTaskRepository::registerModule($this->app, $this->operationClasses());
        $this->app->extend(CreateTaskAction::class, static fn (CreateTaskAction $action, Application $app) =>
            $action->withProjection($app->make(ProjectProjectionAction::class)));
        $this->app->when(CreateTaskFromSourceAction::class)->needs(\Closure::class)->give(
            static fn () => static function (Connection $db, string $company, string $actor, string $assignee, ?string $project): void {
                ProjectWorkspaceRepository::assertRoster($db, $company, [$actor, $assignee]);
                if ($project !== null) {
                    ProjectWorkspaceRepository::assertTaskWrite($db, $company, $assignee, $project);
                }
            },
        );
        $this->app->when(CreateTaskFromSourceRepository::class)->needs(WireClient::class)->give(static function (Application $app): WireClient {
            $origin = getenv('FLEXCRM_MESSENGER_WIRE_ORIGIN') ?: $app['config']->get('verticals.messenger_wire_origin', '');
            $origins = is_string($origin) && str_starts_with($origin, 'https://') ? ['messenger' => $origin] : [];

            return new WireClient($app->make(WireProtocol::class), new CurlWireTransport($origins, curl_init(...), curl_exec(...)),
                $app->make(DatabaseManager::class)->getConnections(...));
        });
        $this->app->bind(ProjectProjectionAction::class, static fn (Application $app) => new ProjectProjectionAction(
            $app->make(ScopedDatabasePort::class),
            $app->make(ProjectProjectionRepository::class),
            $app->bound(ProjectProjectionAction::WRITE_GUARD) ? $app->make(ProjectProjectionAction::WRITE_GUARD) : null,
        ));
        $this->app->singleton(ReadTaskCalendarWindowQuery::class);
    }
    public function boot(): void
    {
        PgTaskRepository::bootModule($this->app);
        $guard = $this->app->make(\Flex\Runtime\TenantSqlGuard::class);
        $guard->register('tenant', 'tasks', 'result_attempts', 'company_id');
        $guard->register('tenant', 'tasks', 'result_files', 'company_id');
        foreach ([TaskTable::TaskWatchers, TaskTable::Dependencies, TaskTable::Timers, TaskTable::TimeLogs] as $physical) {
            foreach ($physical->names() as $name) {
                $guard->register('tenant', 'tasks', $name, 'company_id');
            }
        }
    }
    public function moduleSlug(): string { return 'tasks'; }
    public function cellId(): string { return 'crm'; }
    public function composerPackage(): string { return 'flexcrm/mod-tasks'; }
    public function ownedSchemas(): array { return ['tasks']; }
    public function serviceProviderClass(): ?string { return self::class; }
    public function entityTypeContributors(): array { return [self::class]; }
    public function permissionCatalogContributors(): array { return [self::class]; }
    public function settingsContributors(): array { return []; }
    public function placements(): array { return []; }
    public function rolePresetGrants(): array { return [new RolePresetGrant('system_account_owner', ['tasks.project.manage'])]; }

    public function operationClasses(): array
    {
        return [
            SearchTasksQuery::class, GetTaskCardQuery::class, GetTaskDependencyGraphQuery::class, GetMemberKpiQuery::class,
            ReadTaskScheduleWindowAction::class, PreviewTaskScheduleAction::class, ApplyTaskScheduleAction::class,
            CreateTaskAction::class, UpdateTaskAction::class, TransitionTaskStatusAction::class, UpdateTaskChecklistAction::class,
            LinkTaskDependencyAction::class, CreateTaskTemplateAction::class, InstantiateTaskTemplateAction::class,
            ConfigureTaskRecurrenceAction::class, LogTaskTimeEntryAction::class, ScheduleWakeupAction::class, DeleteTaskAction::class,
        ];
    }

    public function eventConsumers(): array
    {
        return [
            new ConsumerRegistration('tasks.deal_won_spawner', 'sales.deal.won.v1', SpawnTasksFromEventAction::class),
            new ConsumerRegistration('tasks.spawn_requested_spawner', 'tasks.spawn_requested.v1', SpawnTasksFromEventAction::class),
        ];
    }

    public function permissions(): array
    {
        return array_map(
            static fn (array $p): PermissionDefinition => new PermissionDefinition($p[0], $p[1], $p[2], $p[3], supportedScopes: $p[4] ?? ['account', 'company', 'department', 'resource'], sensitive: $p[5] ?? false),
            [
                ['tasks.project.manage', 'tasks', 'Manage task projects', 'Manage project workspaces and task planning records.', ['company'], true],
                ['tasks.task.view', 'tasks', 'View tasks', 'Allows searching tasks, reading task cards, and inspecting DAG dependencies.'],
                ['tasks.task.create', 'tasks', 'Create tasks', 'Allows creating tasks and instantiating task templates.'],
                ['tasks.task.edit', 'tasks', 'Edit tasks', 'Allows updating tasks, checklists, DAG links, and RRULE recurrences.'],
                ['tasks.task.submit', 'tasks', 'Submit tasks for review', 'Allows assignees to submit their tasks for review.'],
                ['tasks.task.complete', 'tasks', 'Complete assigned tasks', 'Allows assignees to complete their tasks.'],
                ['tasks.task.accept', 'tasks', 'Review submitted tasks', 'Allows accepting or rejecting submitted tasks within the granted scope.'],
                ['tasks.task.transition', 'tasks', 'Transition task status', 'Allows transitioning task lifecycle statuses under StateMachineSqlGuard and DoD checks.'],
                ['tasks.task.delete', 'tasks', 'Delete tasks', 'Allows soft-deleting tasks via two-phase ConfirmationGate approval.', null, true],
                ['tasks.template.create', 'tasks', 'Create task templates', 'Allows creating reusable task templates with roleBinding and dag_edges.'],
                ['tasks.time.log', 'tasks', 'Log task time', 'Allows recording time entries in whole seconds on tasks.'],
                ['tasks.kpi.view', 'tasks', 'View task KPI', 'Allows reading member task KPI summaries in integer seconds.'],
                ['wire.tasks.schedule_wakeup', 'wire', 'Schedule task wakeups via Wire', 'Internal Wire capability to schedule or cancel delayed task wakeups.', ['account'], true],
            ],
        );
    }

    public function permissionMetadata(): array
    {
        $metadata = ['tasks.project.manage' => ['legacy_aliases' => ['tsk.project.manage'], 'fls_fields' => array_keys(self::projectFields())]];
        foreach (['create', 'view', 'edit', 'submit', 'complete', 'accept'] as $action) {
            $metadata['tasks.task.'.$action] = ['legacy_aliases' => ['tsk.task.'.$action]];
        }

        $metadata['tasks.task.view']['fls_fields'] = ['id', 'project_id', 'stage_id', 'sprint_id', 'task_type_id', 'parent_task_id', 'title', 'description', 'assignee_id', 'author_id', 'department_id', 'planned_start_at', 'due_at', 'estimated_seconds', 'requires_acceptance', 'custom_data', 'status', 'version', 'rework_count', 'started_at', 'submitted_at', 'completed_at', 'actions', 'resultFormats', 'attemptsSummary', 'attemptsSummary.count', 'activeTimer', 'activeTimer.task_id', 'activeTimer.started_at', 'checklistCount', 'coassigneeCount', 'watcherCount', 'dependencyCount', 'attemptNo', 'reviewState', 'submittedAt', 'decidedAt', 'result', 'result.text', 'result.url', 'result.files', 'result.files.nodeId', 'result.files.revisionId', 'result.files.revisionKind', 'reason'];
        $metadata['tasks.task.submit']['fls_fields'] = ['result', 'result.text', 'result.url', 'result.files', 'result.files.nodeId', 'result.files.revisionId'];
        $metadata['tasks.task.accept']['fls_fields'] = ['reason'];
        $metadata['tasks.task.edit']['fls_fields'] = ['reason', 'title', 'description', 'assignee_id', 'project_id', 'stage_id', 'sprint_id', 'task_type_id', 'parent_task_id', 'department_id', 'due_at', 'requires_acceptance', 'custom_data'];

        return $metadata;
    }

    private static function projectFields(): array
    {
        return array_fill_keys([
            'code', 'name', 'owner_id', 'description', 'department_id', 'group_id', 'default_task_type_id',
            'auto_schedule_dag', 'status', 'visibility', 'goal', 'startsOn', 'endsOn', 'tags', 'guestScope',
            'switches', 'switches.drive', 'switches.chat', 'switches.tasks', 'switches.feed', 'switches.notifications',
            'memberRefs', 'memberRefs.userId', 'memberRefs.role', 'retry_operation_id', 'user_id', 'role', 'action',
        ], ['mode' => 'read_write']) + array_fill_keys([
            'id', 'company_id', 'version', 'acl_epoch', 'provisioning_state', 'operation_id', 'drive_id',
            'chat_space_id', 'feed_group_id', 'capabilities', 'fence_pending', 'resources', 'resources.drive',
            'resources.chat', 'resources.feed',
        ], ['mode' => 'read_only']);
    }

    public function presetMetadata(): array
    {
        return ['system_account_owner' => ['grants' => ['tasks.project.manage' => [
            'data_scope' => 'company', 'field_policy' => ['default_mode' => 'hidden', 'fields' => self::projectFields()],
        ]]]];
    }

    public function entityTypes(): array
    {
        return [new EntityTypeDescriptor(
            typeKey: EntityTypeKey::fromString('tasks.task'), ownerApp: 'crm', qualifiedTable: 'tasks.tsk_tasks', displayName: 'Task',
            retentionProfile: new RetentionProfile(defaultLegalBasis: '152fz_art21', supportsLegalHold: true), supportsBoards: true, supportsSavedViews: true,
            extensions: [
                'discussionProfile' => new DiscussionProfile(enabled: true),
                'driveProfile' => new DriveProfile(enabled: true, profileCode: 'task_drive'),
            ],
        )];
    }

    public function homeApp(): ?string { return $this->cellId(); }
    public function slotContributions(): array { return []; }
    public function adminAssets(): array { return []; }
}
