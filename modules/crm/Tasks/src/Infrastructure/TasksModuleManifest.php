<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Tasks\Infrastructure;

use FlexCrm\Modules\Tasks\Application\Actions\{ConfigureTaskRecurrenceAction, CreateTaskAction, CreateTaskTemplateAction, DeleteTaskAction, InstantiateTaskTemplateAction, LinkTaskDependencyAction, LogTaskTimeEntryAction, ScheduleWakeupAction, SpawnTasksFromEventAction, TransitionTaskStatusAction, UpdateTaskAction, UpdateTaskChecklistAction};
use FlexCrm\Modules\Tasks\Application\Queries\{GetMemberKpiQuery, GetTaskCardQuery, GetTaskDependencyGraphQuery, SearchTasksQuery};
use FlexCrm\Modules\Tasks\Infrastructure\Persistence\Pg\PgTaskRepository;
use FlexCrm\Sdk\Access\{PermissionCatalogContributor, PermissionDefinition};
use FlexCrm\Sdk\Entity\{DiscussionProfile, DriveProfile, EntityTypeContributor, EntityTypeDescriptor, EntityTypeKey, RetentionProfile};
use FlexCrm\Sdk\Events\ConsumerRegistration;
use FlexCrm\Sdk\ModuleManifest;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Support\ServiceProvider;

final class TasksModuleManifest extends ServiceProvider implements ModuleManifest, PermissionCatalogContributor, EntityTypeContributor
{
    public function __construct(mixed $app = null) { if ($app instanceof Application) { parent::__construct($app); } }
    public function register(): void { PgTaskRepository::registerModule($this->app, $this->operationClasses()); }
    public function boot(): void { PgTaskRepository::bootModule($this->app); }
    public function moduleSlug(): string { return 'tasks'; }
    public function cellId(): string { return 'crm'; }
    public function composerPackage(): string { return 'flexcrm/mod-tasks'; }
    public function ownedSchemas(): array { return ['tasks']; }
    public function serviceProviderClass(): ?string { return self::class; }
    public function entityTypeContributors(): array { return [self::class]; }
    public function permissionCatalogContributors(): array { return [self::class]; }
    public function settingsContributors(): array { return []; }
    public function placements(): array { return []; }
    public function rolePresetGrants(): array { return []; }

    public function operationClasses(): array
    {
        return [
            SearchTasksQuery::class, GetTaskCardQuery::class, GetTaskDependencyGraphQuery::class, GetMemberKpiQuery::class,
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
        $metadata = [];
        foreach (['create', 'edit', 'submit', 'complete', 'accept'] as $action) {
            $metadata['tasks.task.'.$action] = ['legacy_aliases' => ['tsk.task.'.$action]];
        }

        return $metadata;
    }

    public function entityTypes(): array
    {
        return [new EntityTypeDescriptor(
            typeKey: EntityTypeKey::fromString('tasks.task'), ownerCell: 'crm', qualifiedTable: 'tasks.tsk_tasks', displayName: 'Task',
            discussionProfile: new DiscussionProfile(enabled: true), driveProfile: new DriveProfile(enabled: true, profileCode: 'task_drive'),
            retentionProfile: new RetentionProfile(supportsLegalHold402Fz: true), supportsBoards: true, supportsSavedViews: true,
        )];
    }
}
