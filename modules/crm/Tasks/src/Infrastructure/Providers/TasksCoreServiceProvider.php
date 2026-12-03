<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Tasks\Infrastructure\Providers;

use FlexChassis\Runtime\SqlGuardChain;
use FlexChassis\Runtime\TenantSqlGuard;
use FlexCrm\Modules\SavedViews\Infrastructure\SavedViewsModuleManifest;
use FlexCrm\Modules\Tasks\Application\Checklist\Ports\ChecklistRepository;
use FlexCrm\Modules\Tasks\Application\Kpi\Ports\PerformanceRepository;
use FlexCrm\Modules\Tasks\Application\Project\Actions\RegisterVerticalTaskTypeAction;
use FlexCrm\Modules\Tasks\Application\Project\Ports\PlanningRepository;
use FlexCrm\Modules\Tasks\Application\Project\Services\ProjectRecordsAdapter;
use FlexCrm\Modules\Tasks\Contracts\ProjectRecords;
use FlexCrm\Modules\Tasks\Contracts\TasksVerticalRegistry;
use FlexCrm\Modules\Tasks\Application\Task\Ports as Task;
use FlexCrm\Modules\Tasks\Application\TimeLog\Ports\TimerRepository;
use FlexCrm\Modules\Tasks\Domain\Wakeup\WakeupTypeRegistry;
use FlexCrm\Modules\Tasks\Infrastructure\Outbox\OutboxTaskEventPublisher;
use FlexCrm\Modules\Tasks\Infrastructure\Outbox\ReconcileTaskPerformanceWakeupHandler;
use FlexCrm\Modules\Tasks\Infrastructure\Outbox\TaskDeadlineWakeupHandler;
use FlexCrm\Modules\Tasks\Infrastructure\Persistence\Repositories as Pg;
use FlexCrm\Modules\Tasks\Infrastructure\StateMachine\TaskStateMachine;
use Illuminate\Routing\Router;
use Illuminate\Support\ServiceProvider;

final class TasksCoreServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        foreach ([
            Task\TaskRepository::class => Pg\PgTaskRepository::class,
            Task\TaskParticipantRepository::class => Pg\PgTaskParticipantRepository::class,
            Task\TaskDeadlineRepository::class => Pg\PgTaskDeadlineRepository::class,
            Task\TaskEventPublisher::class => OutboxTaskEventPublisher::class,
            Task\TaskStateMachine::class => TaskStateMachine::class,
            ChecklistRepository::class => Pg\PgChecklistRepository::class,
            TimerRepository::class => Pg\PgTimerRepository::class,
            PerformanceRepository::class => Pg\PgPerformanceRepository::class,
            PlanningRepository::class => Pg\PgPlanningRepository::class,
            ProjectRecords::class => ProjectRecordsAdapter::class,
            TasksVerticalRegistry::class => RegisterVerticalTaskTypeAction::class,
        ] as $port => $adapter) {
            $this->app->bind($port, $adapter);
        }
        foreach ([WakeupTypeRegistry::DueReminder, WakeupTypeRegistry::OverdueEscalation] as $type) {
            $key = TaskDeadlineWakeupHandler::class.':'.$type->value;
            $this->app->bind($key, fn ($app): TaskDeadlineWakeupHandler =>
                $app->makeWith(TaskDeadlineWakeupHandler::class, ['type' => $type]));
            $this->app->tag($key, SavedViewsModuleManifest::WAKEUP_HANDLERS_TAG);
        }
        $this->app->tag(ReconcileTaskPerformanceWakeupHandler::class, SavedViewsModuleManifest::WAKEUP_HANDLERS_TAG);
    }

    public function boot(TenantSqlGuard $tenant, SqlGuardChain $guards): void
    {
        foreach ([
            'tsk_task_types', 'tsk_projects', 'tsk_stages', 'tsk_sprints', 'tsk_tasks', 'tsk_task_targets',
            'tsk_task_coassignees', 'tsk_task_watchers', 'tsk_checklist_items', 'tsk_timers',
            'tsk_time_logs', 'tsk_user_performance_daily',
        ] as $table) {
            foreach (['tenant', 'tenant_queue'] as $connection) {
                $tenant->register($connection, 'tasks', $table, 'company_id');
            }
        }
        $guards->protectState('tenant', 'tasks.tsk_tasks', ['status']);
        $guards->protectState('tenant_queue', 'tasks.tsk_tasks', ['status']);
        TasksEndpointCatalog::registerCore($this->app->make(Router::class), $this->app);
    }
}
